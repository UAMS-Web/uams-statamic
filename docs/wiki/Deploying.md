Each deploy pulls the site repository, brings the submodules to the commits it records, installs the dependencies, builds the front end, and refreshes Statamic's caches. The temporary test server is deployed from GitHub Actions; see [The test server](#the-test-server). The rest of this page is the scripts for two deploy tools, Ploi and Forge. Each tool fills in the placeholders (`{SITE_DIRECTORY}`, `$FORGE_SITE_PATH` and the rest) for the site it deploys.

## Steps

1. **Skip a quick deploy for a commit made on the server.** When a quick deploy is triggered by a commit whose message carries `[BOT]`, the script exits; a deploy started by hand still runs. Nothing adds that mark today: the commit command in [`config/statamic/git.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/config/statamic/git.php) does not, so a commit made on a server and pushed to this repository would start a deploy.
2. **Pull and update the submodules:** `git pull`, then `git submodule update --init --recursive` (see [Git submodules](Git-submodules.md)).
3. **Install the PHP dependencies** without the development packages. The install also publishes the add-ons' front-end files: Composer's `post-autoload-dump` script runs `php artisan statamic:install`, which publishes each add-on's assets to `public/vendor/<package>`. Two of them are the Aether Page Builder's Embedded Form scripts, `public/vendor/aether-page-builder/frontend/embedded-forms.js` and the frame resizer `uams-iframe-resizer.js` beside it (published from the site since v0.8.0, in place of a CDN copy); both are git-ignored and exist only once published. To publish it again by hand, run `php artisan vendor:publish --tag=aether-page-builder --force`.
4. **Pin npm, then install and build the front end.** `.npmrc` sets `engine-strict` against `engines.npm >= 11.10.0`, and Node 22 bundles npm 10.9.x, so `npm ci` fails with `EBADENGINE` unless npm is raised first ([UAMS-Web/uams-statamic-archive#1826](https://github.com/UAMS-Web/uams-statamic-archive/issues/1826)). There are two builds: `npm run build` for the public site and `npm run cp:build` for the site's own Control Panel fields. Git ignores what both write, so a deploy that skips one keeps the old files, or has none.
5. **Update the database.** `php artisan migrate --force` runs the new migrations, and `php artisan assets:sync-from-yaml` copies the asset details that came with the `content` submodule into the database.
6. **Reload PHP-FPM.**
7. **Refresh the caches:** the application, configuration and route caches, the Stache, the queue workers, the search indexes and the static cache. `statamic:stache:warm` builds the indexes the site uses, so that no visitor waits for them. `cache:clear` removes the indexes and keeps the list of their names, which is how the warm knows what to build ([#2766](https://github.com/UAMS-Web/uams-statamic/issues/2766)). `aether-clinical` adds the indexes of its provider, location, area of expertise, and clinical resource lists to that list when a warm starts, so the warm builds them even on a new server or for a filter that a release adds ([aether-clinical#498](https://github.com/UAMS-Web/aether-clinical/issues/498)). Any other new index is still left for the first visit that needs it: any on a new server, and one for a filter or sort that a release adds. With the full content, a warm from an empty cache takes many minutes (about 14 in one measurement on a development computer), so let it finish before visitors arrive on a new server.
8. **Rebuild the structured data before visitors ask for it.** `cache:clear` also removes every saved copy of each page's JSON-LD. Without one, the first request to a page builds it while the visitor waits: measured locally on the homepage, 35.3 s against 5.5 s for the next request ([#2128](https://github.com/UAMS-Web/uams-statamic/issues/2128)). `schema-templates:warm-json-ld-cache` requests the homepage and the other URLs each site's globals name, so those copies exist again. It runs after `statamic:static:clear`, because a request the old static cache answers would not rebuild anything, and before `statamic:static:warm`, so the pages that warm stores carry the rebuilt JSON-LD.

**Note:** pending changes to `people` entries live under `storage/`. Both scripts deploy into the same directory, so they keep them. A deploy that builds each release in a fresh directory has to share that folder across releases; see [Working copies of people entries](Working-copies-of-people-entries.md).

## Before the first deploy

The scripts expect a server that already has these:

- PHP 8.4 with the Imagick extension, Composer, and Node.js 22.
- Read access to this repository and its five submodules, which are private.
- An `.env` file made from `.env.example`, with a key from `php artisan key:generate`.
- The headless Chrome that makes news release PDFs, installed for the account PHP runs as: `npx --no-install puppeteer browsers install chrome-headless-shell`, after `npm ci`. Neither script installs it. Run it again when an update moves Puppeteer.
- The programs that make uploaded images smaller: `jpegoptim`, `optipng` and `gifsicle`. See [Programs the server needs](Image-uploads.md#programs-the-server-needs).
- A queue worker, and the scheduler every minute: see the [production queue runbook](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/runbooks/production-queue.md) and [Scheduled tasks](Scheduled-tasks.md).
- The [web server settings](Web-server-configuration.md).

## Edits made on the server

A save in the Control Panel changes files in the submodules on the server. `git submodule update` moves each submodule to the commit the site repository records, and that affects those edits:

- **An edit that is not committed** stays, unless the new commit changes the same file. Then the update fails for that submodule, which stays at its old commit. The scripts below do not check for it, so read the deploy's output.
- **An edit committed on the server** is no longer in the folder after the update, unless the recorded commit contains it. The commit itself is still in the submodule's repository on the server.

How production's edits get back to the content repositories is not decided yet ([#253](https://github.com/UAMS-Web/uams-statamic/issues/253), [#254](https://github.com/UAMS-Web/uams-statamic/issues/254)). Until it is, look at `git submodule status` and `git status` in each submodule before a deploy to a server where people edit.

## Ploi

```bash
if [[ {COMMIT_MESSAGE} =~ "[BOT]" ]] && [[ {DEPLOYMENT_SOURCE} == "quick-deploy" ]]; then
    echo "Automatically committed on production. Nothing to deploy."
    {DO_NOT_NOTIFY}
    exit 0
fi

cd {SITE_DIRECTORY}
git pull origin {BRANCH}
git submodule update --init --recursive
{SITE_COMPOSER} install --no-interaction --prefer-dist --optimize-autoloader --no-dev

# .npmrc sets engine-strict against engines.npm >= 11.10.0, and Node 22 bundles
# npm 10.9.x, so npm ci fails with EBADENGINE unless npm is pinned first.
npm install -g npm@^11.10.0
npm ci
npm run build
npm run cp:build

{SITE_PHP} artisan migrate --force
{SITE_PHP} artisan assets:sync-from-yaml

{RELOAD_PHP_FPM}

{SITE_PHP} artisan cache:clear
{SITE_PHP} artisan config:cache
{SITE_PHP} artisan route:cache
{SITE_PHP} artisan statamic:stache:warm
{SITE_PHP} artisan queue:restart
{SITE_PHP} artisan statamic:search:update --all
{SITE_PHP} artisan statamic:static:clear
{SITE_PHP} artisan schema-templates:warm-json-ld-cache
{SITE_PHP} artisan statamic:static:warm --queue

echo "Application deployed!"
```

## Forge

```bash
if [[ $FORGE_QUICK_DEPLOY == 1 ]]; then
    if [[ $FORGE_DEPLOY_MESSAGE =~ "[BOT]" ]]; then
        echo "Automatically committed on production. Nothing to deploy."
        exit 0
    fi
fi

cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH
git submodule update --init --recursive
$FORGE_COMPOSER install --no-interaction --prefer-dist --optimize-autoloader --no-dev

# .npmrc sets engine-strict against engines.npm >= 11.10.0, and Node 22 bundles
# npm 10.9.x, so npm ci fails with EBADENGINE unless npm is pinned first.
npm install -g npm@^11.10.0
npm ci
npm run build
npm run cp:build

$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan assets:sync-from-yaml

( flock -w 10 9 || exit 1
    echo 'Restarting FPM...'; sudo -S service $FORGE_PHP_FPM reload ) 9>/tmp/fpmlock

$FORGE_PHP artisan cache:clear
$FORGE_PHP artisan config:cache
$FORGE_PHP artisan route:cache
$FORGE_PHP artisan statamic:stache:warm
$FORGE_PHP artisan queue:restart
$FORGE_PHP artisan statamic:search:update --all
$FORGE_PHP artisan statamic:static:clear
$FORGE_PHP artisan schema-templates:warm-json-ld-cache
$FORGE_PHP artisan statamic:static:warm --queue
```

## The test server

The [Deploy to the test server](https://github.com/UAMS-Web/uams-statamic/actions/workflows/deploy-test-server.yml) workflow deploys one release tag to the temporary test server over SSH. A run waits for a reviewer before it connects.

### Start and approve a deploy

1. **Start it.** Publishing a release starts a run for that release, pre-releases included. To deploy a release again, open the workflow, choose **Run workflow** on `main` and enter its tag, such as `v0.54.0`.
2. **Approve it.** The run waits on the `test-server` environment. A reviewer of that environment opens the run, chooses **Review deployments** and approves or rejects it. Runs go one at a time, so a run left waiting holds back the next one: reject a run nobody wants. Only one run can be held back: a newer one cancels it, so check that a rollback started while another run waits was not cancelled by a new release.
3. **Read the result.** The log ends with the commit, the Laravel version, the status of the home page and the Control Panel sign-in page, and `Deployed <tag>`. A failed step fails the run.

### What a deploy does

[`scripts/deploy-release.sh`](https://github.com/UAMS-Web/uams-statamic/blob/main/scripts/deploy-release.sh) runs on the server. It checks first, and changes nothing unless every check passes:

- The checkout has no uncommitted edit and no commit that is not on `main`, and no other deploy is still running. Edits in the `content` and `users` submodules are the exception, because the Control Panel saves there: the deploy backs them up and keeps them.
- Git tracks every file in the folders the application loads: `app`, `bootstrap`, `config`, `database`, `lang`, `resources` and `routes`. A file that `.gitignore` names does not count.
- No untracked file is where the release has one of its own.
- The database is SQLite, and the account may reload PHP-FPM.
- The tag exists and is on `main`.

When one of the two file checks fails, the log names the files: move or delete them on the server, then run the workflow again. An untracked file anywhere else is named in a warning, and the deploy carries on and leaves it there. The files add-ons publish under `public/vendor` and the CPU profile an interrupted Node run leaves are expected, so the log does not mention them.

It then backs up the database and those edits, moves the checkout and the submodules to the release, installs and builds, migrates, syncs the asset metadata when the release changed it, and refreshes the caches. Unlike the scripts above, it keeps the development packages and runs no search or queue command.

The log is public, so it names only the steps, commits, tags and the files a check found, never what is in them. What each command printed is in `deploy.log` on the server, in that deploy's folder under `~/deploy-backups`, next to the database backup. Nothing deletes those folders.

### Check the database and homepages

Before approving a database change, pause writes and test a backup in isolation. The test server runs migrations after both builds.

Compare `php artisan migrate:status` before and after the upgrade.

**From v0.57.0 to v0.58.0** there are five migrations. They add columns and one table, and remove nothing.

| Migration | What it adds |
| --- | --- |
| `add_redirect_columns_to_link_health_occurrences_table` | Where a link ended when its address redirects |
| `add_scope_anchors_to_link_health_runs_table` | Which scans looked for page sections |
| `create_link_health_dismissals_table` | Who accepted a broken link, when and why |
| `add_report_columns_to_link_health_tables` | What the [Link Health report](Site-add-ons.md#link-checks) filters by |
| `add_review_to_lms_quiz_attempts_table` | Who reviewed a quiz attempt, and when |

Three more things to do once, for this upgrade:

- **Let the Stache warm finish before visitors arrive.** The new clinical lists need indexes that the old release never built. See step 7 of [Steps](#steps).
- **Run `php artisan pubmed:warm`.** This deploy still empties the old copy of the PubMed citations. Later deploys keep them ([#2585](https://github.com/UAMS-Web/uams-statamic/issues/2585)).
- **Set up the queue for the link scans.** A full scan can now run for five hours. See [Scheduled tasks](Scheduled-tasks.md#the-link-scans-need-a-longer-limit).

**From v0.56.0 to v0.57.0** there are eight: seven for course records and one that adds `scope_entry` to link checks. See [Site add-ons](Site-add-ons.md#before-updating-a-site) for the separate course collections and the renamed points of interest collection.

The workflow checks that the main homepage and the Control Panel sign-in page respond. Verify the [homepage warmup](Page-request-cost.md#which-pages-are-ready-before-a-visit) separately before allowing writes again.

### Roll back

Keep writes paused. Save the failed state and account for any edits made since the first backup. Check whether the older release can use the current database before running another deployment. If a restore is needed, recover the database and the matching code together.

1. Find the line `Roll back to:` in the run's log. It gives the commit that was serving before the deploy, and its release tag. A run that failed partway prints it again at the end.
2. Run the workflow by hand with that tag, and approve it.

Two cases need a person on the server:

- **A migration that ran is not undone.** Where the older release cannot use the migrated database, restore `database.sqlite` from the folder under `~/deploy-backups` that the failed run's log names after `Backup folder:`. Use the first attempt's backup after verifying it. A later copy can already contain the changes.
- **The commit has no release tag.** The log says `no release tag, so by hand`, because the workflow deploys tags only.

### Settings

The `test-server` environment holds the required reviewers and these secrets. A run without one of them fails and names it.

| Secret | Value |
| --- | --- |
| `DEPLOY_HOST` | The server's name or address |
| `DEPLOY_KNOWN_HOSTS` | The server's line for an SSH `known_hosts` file, starting with the same name or address |
| `DEPLOY_USER` | The account that owns the application, not `root` |
| `DEPLOY_PATH` | The application's directory, as an absolute path |
| `DEPLOY_SSH_KEY` | The private key that account accepts, without a passphrase |

The account also needs to run `sudo systemctl reload php8.4-fpm` without a password, and nothing else as `root`.

## Reference

- [Web server configuration](Web-server-configuration.md): the NGINX cache settings that go with a deploy.
- [Git submodules](Git-submodules.md)
- [Working copies of people entries](Working-copies-of-people-entries.md)
