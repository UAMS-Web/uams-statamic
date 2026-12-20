#!/usr/bin/env bash
#
# Deploys one release tag to a server that holds a checkout of this application (#2171).
#
#   bash deploy-release.sh <tag> <application directory>
#
# Runs ON the server, as the account that owns the application. `scripts/deploy-test-server.sh`
# sends it over SSH from `.github/workflows/deploy-test-server.yml`, so the copy that runs is the
# workflow's and not the checkout's.
#
# THE OUTPUT IS PUBLIC, because the workflow's log is. It prints step names, commits, tags and
# status codes. What the commands print goes to a log on the server, kept with that deploy's
# backup under ~/deploy-backups. Do not print a path outside the repository, an address, a file's
# contents or a command's output.
#
# Every check runs before the first write. A deploy that then fails leaves a marker in the git
# directory, so the next run still knows which commit was serving before it.

set -Eeuo pipefail

# An SSH command gets no login profile, and npm 11 may be installed under the account's home.
export PATH="$HOME/.local/bin:$PATH"

# The submodules the Control Panel writes to. An uncommitted edit in one is expected: it is backed
# up, and `git submodule update` carries it over or fails. An edit anywhere else stops the deploy.
readonly EDITABLE_SUBMODULES=(content users)

# The folders whose files the application loads by being there: classes, settings, migrations,
# translations, templates and routes. An untracked file in one can change the site, so it stops the
# deploy. Anywhere else it is only named.
readonly LOADED_FOLDERS=(app bootstrap config database lang resources routes)

STEP='Start'
LOG=/dev/null
MARKER=''
ROLLBACK=''
ROLLBACK_NAME=''
STARTED=false

say() { printf '%s\n' "$*"; }

# A check that fails before anything is written.
stop() {
    say "STOPPED without changing anything: $*"
    STEP=''
    exit 1
}

# Run one step, sending what it prints to the log on the server. Call it as a plain command, never
# in an `if` or before `||`: there, bash ignores a failure inside a function.
run() {
    STEP=$1
    shift
    say "$STEP"
    printf '\n== %s\n' "$STEP" >> "$LOG"
    "$@" >> "$LOG" 2>&1
}

finish() {
    local status=$?

    if [ "$status" -eq 0 ]; then
        return
    fi

    if [ -n "$STEP" ]; then
        say "FAILED at: $STEP"
    fi

    if [ "$STARTED" = true ]; then
        say "Roll back to: $ROLLBACK_NAME"
        say 'The full output is in deploy.log, in the newest folder of ~/deploy-backups on the server.'
    fi

    # Always 1: a program here can exit 255, which ssh uses for a connection that failed
    exit 1
}

is_editable() {
    local name
    for name in "${EDITABLE_SUBMODULES[@]}"; do
        if [ "$name" = "$1" ]; then
            return 0
        fi
    done

    return 1
}

# Whether a submodule sits at a commit an unfinished deploy could have left it at.
is_known_submodule_commit() {
    local commit current
    current=$(git -C "$1" rev-parse HEAD)

    while IFS= read -r commit; do
        if [ "$(git rev-parse "$commit:$1" 2> /dev/null)" = "$current" ]; then
            return 0
        fi
    done < "$MARKER"

    return 1
}

# One path a line, behind a dash so that no file name can start a line of the workflow's log.
list_paths() {
    sed 's/^/- /' <<< "$1"
}

# Stop on any local change that is not one of the expected ones.
check_local_edits() {
    local status line path state loaded untracked=''

    loaded=$(git -c core.quotePath=false ls-files --others --exclude-standard -- "${LOADED_FOLDERS[@]}")
    if [ -n "$loaded" ]; then
        stop "git does not track these files, and the application loads the folders they are in. Move or delete them on the server:
$(list_paths "$loaded")"
    fi

    # Porcelain v2 gives a submodule's state as S, then C (commit), M (edits), U (untracked)
    status=$(git -c core.quotePath=false status --porcelain=v2 --untracked-files=normal --ignore-submodules=none)

    while IFS= read -r line; do
        case "$line" in
            '') ;;
            # Files the add-ons publish on install, and a profile an interrupted Node run leaves
            '? public/vendor/'* | '? CPU.'*'.cpuprofile') ;;
            '? '*) untracked+="${line:2}"$'\n' ;;
            '1 .M S'*)
                state=${line:5:4}
                path=$(cut -d ' ' -f 9- <<< "$line")
                if [ "${state:1:1}" = C ] && ! { [ -f "$MARKER" ] && is_known_submodule_commit "$path"; }; then
                    stop "the $path submodule is not at the commit the site records."
                fi
                if [ "${state:2:2}" != '..' ]; then
                    is_editable "$path" || stop "the $path submodule has uncommitted edits."
                    say "Keeping the uncommitted edits in the $path submodule."
                fi
                ;;
            '1 '*) stop "$(cut -d ' ' -f 9- <<< "$line") has an uncommitted edit." ;;
            *) stop 'a file is renamed or unmerged. Run git status on the server.' ;;
        esac
    done <<< "$status"

    if [ -n "$untracked" ]; then
        say 'WARNING: git does not track these, and the deploy leaves them alone:'
        list_paths "${untracked%$'\n'}"
    fi
}

# Stop on an untracked file where the release has one of its own. `git checkout` refuses it too,
# but only once the deploy has started. Like git, this ignores a file .gitignore names.
check_overwrites() {
    local added path parent blocking paths=()
    added=$(git -c core.quotePath=false diff-tree -r --no-renames --ignore-submodules=none --diff-filter=A --name-only HEAD "$1")

    while IFS= read -r path; do
        if [ -z "$path" ]; then
            continue
        fi
        paths+=("$path")
        # A file where the release needs a folder is in the way as well
        parent=$path
        while [[ "$parent" == */* ]]; do
            parent=${parent%/*}
            if [ -L "$parent" ] || [ -f "$parent" ]; then
                paths+=("$parent")
            fi
        done
    done <<< "$added"

    # With no path to ask about, `ls-files` would list every untracked file
    if [ "${#paths[@]}" -eq 0 ]; then
        return
    fi

    blocking=$(printf '%s\0' "${paths[@]}" | xargs -0 git --literal-pathspecs -c core.quotePath=false ls-files --others --exclude-standard -- | LC_ALL=C sort -u)
    if [ -n "$blocking" ]; then
        stop "the release would overwrite these files, which git does not track. Move or delete them on the server:
$(list_paths "$blocking")"
    fi
}

# One configuration value, as the running site reads it.
app_config() {
    php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo config($argv[1]);
    ' -- "$1"
}

# VACUUM INTO takes a consistent copy of a database in use, which a plain `cp` does not.
backup_database() {
    php -r '
        $pdo = new PDO("sqlite:".$argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("VACUUM INTO ".$pdo->quote($argv[2]));
    ' -- "$1" "$2"
    test -s "$2"
}

# The tracked edits as a patch, and the new files as an archive.
backup_submodule_edits() {
    local name
    for name in "${EDITABLE_SUBMODULES[@]}"; do
        git -C "$name" diff --binary HEAD > "$1/$name.patch"
        git -C "$name" ls-files --others --exclude-standard -z > "$1/$name.list"
        tar -C "$name" --null -T "$1/$name.list" -cf "$1/$name.tar"
    done
}

update_submodules() {
    local status
    git submodule update --init --recursive
    status=$(git submodule status --recursive)
    printf '%s\n' "$status"

    # A leading -, + or U is a submodule that is missing, at another commit, or unmerged
    if grep -q '^[^ ]' <<< "$status"; then
        return 1
    fi
}

# The paths of the submodules a commit records.
submodule_paths() {
    git ls-tree -r --full-tree "$1" | sed -n 's/^160000 commit [0-9a-f]*\t//p' | LC_ALL=C sort
}

# A checkout leaves the folder of a submodule the target does not record, and a later deploy of a
# release that has it would stop on the folder as untracked. `deinit` refuses a folder that holds
# uncommitted work.
remove_dropped_submodules() {
    local path dropped
    dropped=$(comm -23 <(submodule_paths HEAD) <(submodule_paths "$1"))

    while IFS= read -r path; do
        if [ -n "$path" ]; then
            git submodule deinit -- "$path"
        fi
    done <<< "$dropped"
}

# The names only, and only in the log: which settings a server has is not for a public page.
missing_env_keys() {
    comm -23 \
        <(sed -nE 's/^([A-Z][A-Z0-9_]*)=.*/\1/p' .env.example | LC_ALL=C sort -u) \
        <(sed -nE 's/^([A-Z][A-Z0-9_]*)=.*/\1/p' .env | LC_ALL=C sort -u)
}

check_page() {
    local code
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 180 "$2" 2> /dev/null) || true
    say "$1: ${code:-no answer}"
    [ "$code" = 200 ]
}

main() {
    local tag=${1:-} app=${2:-}
    local database fpm target backup missing strategy version previous_content target_content url
    local unfinished=false

    trap finish EXIT

    # ---- Checks. Nothing in the checkout, the database or the caches changes in this part.

    STEP='Check the tag and the checkout'
    [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || stop 'the tag is not a release tag such as v1.2.3.'
    [ -n "$app" ] && cd -- "$app" 2> /dev/null || stop 'the application directory cannot be opened.'
    [ -e .git ] && [ -f artisan ] && [ -f .env ] || stop 'the application directory does not hold an installed copy of the site.'

    # GitHub runs one deploy at a time, but a run that is cancelled or loses its connection can
    # leave its step running here. Every step inherits the lock, so it is free once they all end.
    exec 9> "$(git rev-parse --git-path deploy-lock)"
    flock -n 9 || stop 'another deploy is still running on the server. Try again when it has ended.'

    MARKER=$(git rev-parse --git-path deploy-unfinished)
    ROLLBACK=$(git rev-parse HEAD)
    if [ -f "$MARKER" ]; then
        unfinished=true
        ROLLBACK=$(head -n 1 "$MARKER")
        say "The last deploy did not finish. It started from $ROLLBACK."
    fi

    check_local_edits
    git merge-base --is-ancestor HEAD origin/main 2> /dev/null || stop 'the checkout is at a commit that is not on main.'

    STEP='Check what the deploy needs'
    database=''
    if [ "$unfinished" = true ] && ! app_config database.default > /dev/null 2>&1; then
        # The unfinished deploy broke the application before it could migrate, so the database is
        # still the one that deploy backed up. Stopping here would block the rollback.
        say 'The application does not start, so the database is not backed up again.'
    else
        [ "$(app_config database.default 2> /dev/null)" = sqlite ] || stop 'the database is not SQLite, the only kind this script backs up.'
        database=$(app_config database.connections.sqlite.database 2> /dev/null)
        [ -f "$database" ] || stop 'the SQLite database file was not found.'
    fi
    fpm="php$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-fpm"
    sudo -n -l systemctl reload "$fpm" > /dev/null 2>&1 || stop "this account may not run: sudo systemctl reload $fpm"

    # Updates the remote-tracking refs and tags only
    STEP='Fetch the release'
    git fetch --quiet --tags --no-recurse-submodules origin '+refs/heads/main:refs/remotes/origin/main' 2> /dev/null || stop 'git fetch failed. Either GitHub did not answer, or a release tag was moved after the server fetched it.'
    target=$(git rev-parse --verify --quiet "refs/tags/$tag^{commit}") || stop "$tag does not exist."
    git merge-base --is-ancestor "$target" origin/main || stop "$tag is not on main."

    STEP='Check the untracked files against the release'
    check_overwrites "$target"

    # The workflow deploys tags, so name the rollback commit's own when it has one
    ROLLBACK_NAME="$ROLLBACK ($(git describe --tags --exact-match --match 'v[0-9]*' "$ROLLBACK" 2> /dev/null || echo 'no release tag, so by hand'))"
    say "Running now: $(git rev-parse HEAD)"
    say "Deploying:   $target ($tag)"
    say "Roll back to: $ROLLBACK_NAME"

    # ---- Writes start here.

    STEP='Create the backup folder'
    backup="$HOME/deploy-backups/$(date -u +%Y%m%dT%H%M%SZ)-$tag-$$"
    # Private, because the copies in it hold account records
    (umask 077 && mkdir -p "$HOME/deploy-backups" && mkdir "$backup")
    LOG="$backup/deploy.log"
    say "Backup folder: ${backup##*/}"
    printf '%s\n' "$ROLLBACK" > "$backup/rollback-commit"

    if [ -n "$database" ]; then
        run 'Back up the database' backup_database "$database" "$backup/database.sqlite"
    fi
    run 'Back up the uncommitted submodule edits' backup_submodule_edits "$backup"

    # The first line is the commit to roll back to; each later line is a release tried since
    [ -f "$MARKER" ] || printf '%s\n' "$ROLLBACK" > "$MARKER"
    printf '%s\n' "$target" >> "$MARKER"
    STARTED=true

    run 'Remove the submodules the release does not have' remove_dropped_submodules "$target"
    run 'Check out the release' git checkout --detach "$target"
    run 'Update the submodules' update_submodules
    run 'Install the PHP packages' composer install --no-interaction --prefer-dist --optimize-autoloader

    STEP='Compare .env with .env.example'
    missing=$(missing_env_keys)
    if [ -n "$missing" ]; then
        printf '\nIn .env.example and not in .env:\n%s\n' "$missing" >> "$LOG"
        say "$(wc -l <<< "$missing" | tr -d ' ') setting(s) in .env.example are not in .env. The names are in deploy.log on the server."
    fi

    run 'Install the npm packages' npm ci
    run 'Build the front end' npm run build
    run 'Build the Control Panel files' npm run cp:build
    run 'Migrate the database' php artisan migrate --force

    # After an unfinished deploy the stored metadata can be any release's, so sync. When git cannot
    # compare the two commits, sync as well: it is only slower.
    STEP='Compare the asset metadata'
    previous_content=$(git rev-parse "$ROLLBACK:content")
    target_content=$(git rev-parse "$target:content")
    if [ "$unfinished" = false ] && git -C content diff --quiet "$previous_content" "$target_content" -- models/assets 2> /dev/null; then
        say 'The asset metadata did not change.'
    else
        run 'Sync the asset metadata' php artisan assets:sync-from-yaml
    fi

    run 'Clear the application cache' php artisan cache:clear
    run 'Cache the configuration' php artisan config:cache
    run 'Cache the routes' php artisan route:cache
    run 'Reload PHP-FPM' sudo -n systemctl reload "$fpm"
    run 'Clear the Stache' php artisan statamic:stache:clear
    run 'Warm the Stache' php artisan statamic:stache:warm
    # Before the JSON-LD: a page the old static cache answers would not rebuild anything
    # The command fails when static caching is off
    STEP='Read the static cache setting'
    strategy=$(app_config statamic.static_caching.strategy 2> /dev/null)
    if [ -n "$strategy" ]; then
        run 'Clear the static cache' php artisan statamic:static:clear
    fi
    run 'Warm the JSON-LD' php artisan schema-templates:warm-json-ld-cache

    STEP='Read the result back'
    version=$(php artisan --version 2> /dev/null)
    [ "$(git rev-parse HEAD)" = "$target" ]
    say "Commit: $target ($tag)"
    say "$version"
    url=$(app_config app.url 2> /dev/null)
    check_page 'Home page' "${url%/}/"
    check_page 'Control Panel sign-in' "${url%/}/cp/auth/login"

    rm -f "$MARKER"
    say "Deployed $tag. Roll back to: $ROLLBACK_NAME"
}

# The commands must not read the rest of this script, which arrives on standard input.
main "$@" < /dev/null
exit 0
