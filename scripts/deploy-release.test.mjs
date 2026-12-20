import { afterAll, beforeAll, beforeEach, describe, expect, it } from 'vitest'
import { spawnSync } from 'node:child_process'
import { chmodSync, cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

// #2171: the test-server deploy. The script that runs on the server is exercised against real git
// repositories in a scratch directory: an `origin` with two releases and two submodules, and a
// clone of it standing in for the server. PHP, Composer, npm, sudo and curl are stubs that log
// their arguments, so a test reads which steps ran and in which order.
//
// On Windows the scripts run under Git's own bash, because a bare `bash` there can be WSL's.

const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '..')
const SERVER_SCRIPT = join(repoRoot, 'scripts', 'deploy-release.sh')
const RUNNER_SCRIPT = join(repoRoot, 'scripts', 'deploy-test-server.sh')
const WORKFLOW = join(repoRoot, '.github', 'workflows', 'deploy-test-server.yml')

const GIT_BASH = 'C:/Program Files/Git/bin/bash.exe'
const BASH = process.platform === 'win32' ? GIT_BASH : 'bash'
const hasBash = process.platform !== 'win32' || existsSync(GIT_BASH)

const SECRETS = ['DEPLOY_HOST', 'DEPLOY_KNOWN_HOSTS', 'DEPLOY_USER', 'DEPLOY_PATH', 'DEPLOY_SSH_KEY']

// Measured on Windows under Git Bash: the slowest test, three deploys, took 17.8 s of the suite's
// 30 s default, so these tests get room on a loaded runner. Other platforms are not yet measured.
const SLOW = 120_000

let scratch
let template
let root
let home
let server

/** The environment git and the scripts run in, cut off from this machine's git configuration. */
const environment = (extra = {}) => ({
    PATH: process.env.PATH,
    SystemRoot: process.env.SystemRoot ?? '',
    TEMP: tmpdir(),
    TMP: tmpdir(),
    HOME: home ?? scratch,
    GIT_CONFIG_NOSYSTEM: '1',
    GIT_CONFIG_GLOBAL: join(scratch, 'gitconfig'),
    ...extra,
})

const git = (cwd, ...args) => {
    const { status, stdout, stderr } = spawnSync('git', args, { cwd, env: environment(), encoding: 'utf8' })
    if (status !== 0) {
        throw new Error(`git ${args.join(' ')} failed: ${stderr}`)
    }

    return stdout.trim()
}

const write = (path, text) => {
    mkdirSync(dirname(path), { recursive: true })
    writeFileSync(path, text)
}

const commit = (cwd, message) => {
    git(cwd, 'add', '-A')
    git(cwd, 'commit', '-q', '-m', message)
}

const stub = (directory, name, body) => {
    write(join(directory, name), `#!/usr/bin/env bash\n${body}`)
    chmodSync(join(directory, name), 0o755)
}

/** Every program the server script calls, other than git. Each call is one line of calls.log. */
const stubPrograms = (directory) => {
    const log = (name) => `echo "${name} $*" >> "$HOME/calls.log"
if [ -f "$HOME/fail" ] && [[ "${name} $*" == *"$(cat "$HOME/fail")"* ]]; then echo "a detail of the server"; exit 255; fi
`
    // An application that does not start does so again once its packages are installed
    stub(directory, 'composer', `${log('composer')}rm -f "$HOME/app-broken"\n`)
    stub(directory, 'npm', log('npm'))
    stub(directory, 'sudo', `${log('sudo')}case "$*" in *' -l '*) [ ! -f "$HOME/no-sudo" ] ;; esac\n`)
    // Git for Windows has no flock. The stub answers for the lock; the kernel's own is not tested.
    stub(directory, 'flock', '[ ! -f "$HOME/locked" ]\n')
    stub(directory, 'curl', `${log('curl')}printf '%s' "$(cat "$HOME/http-status" 2> /dev/null || echo 200)"\n`)
    stub(directory, 'php', `if [ "$1" = artisan ]; then
${log('php')}
if [ "$2" = statamic:static:clear ] && [ -f "$HOME/no-static-cache" ]; then exit 1; fi
if [ "$2" = --version ]; then echo 'Laravel Framework 13.0.0'; fi
exit 0
fi
case "$2" in
  *VACUUM*) cp "$4" "$5" ;;
  *PHP_MAJOR_VERSION*) printf '8.4' ;;
  *) if [ -f "$HOME/app-broken" ]; then exit 255; fi
    case "$4" in
      database.default) printf 'sqlite' ;;
      database.connections.sqlite.database) printf '%s' "$HOME/site/database.sqlite" ;;
      statamic.static_caching.strategy) [ -f "$HOME/no-static-cache" ] || printf 'half' ;;
      app.url) printf 'https://site.test' ;;
    esac ;;
esac
`)
}

/** Build `origin`, its submodules and the server's clone at v1.0.0, once; each test copies them. */
const buildTemplate = () => {
    for (const name of ['content', 'users']) {
        const path = join(template, name)
        mkdirSync(path, { recursive: true })
        git(path, 'init', '-q', '-b', 'main')
        write(join(path, 'models/assets/one.yml'), 'alt: one\n')
        write(join(path, 'page.md'), 'first\n')
        commit(path, 'First')
    }

    const origin = join(template, 'origin')
    mkdirSync(origin, { recursive: true })
    git(origin, 'init', '-q', '-b', 'main')
    write(join(origin, 'artisan'), '')
    write(join(origin, 'app.txt'), 'first\n')
    write(join(origin, 'public/index.php'), '')
    write(join(origin, '.env.example'), 'APP_URL=\nNEW_SETTING=\n')
    write(join(origin, '.gitignore'), '/.env\n/database.sqlite\n')
    git(origin, 'submodule', '--quiet', 'add', '../content', 'content')
    git(origin, 'submodule', '--quiet', 'add', '../users', 'users')
    commit(origin, 'First')
    git(origin, 'tag', 'v1.0.0')

    write(join(origin, 'app.txt'), 'second\n')
    commit(origin, 'Second')
    git(origin, 'tag', 'v1.1.0')

    // The third release alone moves the content submodule, and an asset's metadata in it
    write(join(template, 'content/models/assets/one.yml'), 'alt: changed\n')
    commit(join(template, 'content'), 'Second')
    git(join(origin, 'content'), 'pull', '-q')
    commit(origin, 'Third')
    git(origin, 'tag', 'v1.2.0-rc.1')

    git(origin, 'checkout', '-q', '-b', 'side')
    write(join(origin, 'app.txt'), 'side\n')
    commit(origin, 'Side')
    git(origin, 'tag', 'v9.0.0')
    git(origin, 'checkout', '-q', 'main')
}

const deploy = (tag, path = '"$HOME/site"') => {
    const input = readFileSync(SERVER_SCRIPT, 'utf8')
    const result = spawnSync(BASH, ['-c', `exec bash -s -- ${tag} ${path}`], { cwd: home, env: environment(), input, encoding: 'utf8' })

    return { status: result.status, output: result.stdout }
}

const calls = () => (existsSync(join(home, 'calls.log')) ? readFileSync(join(home, 'calls.log'), 'utf8').trim().split('\n') : [])
const head = () => git(server, 'rev-parse', 'HEAD')
const at = (tag) => git(join(root, 'origin'), 'rev-parse', `${tag}^{commit}`)
const backups = () => (existsSync(join(home, 'deploy-backups')) ? readdirSync(join(home, 'deploy-backups')) : [])

/** Nothing was written: the checkout has not moved, and no program that changes anything ran. */
const expectUntouched = (before) => {
    expect(head()).toBe(before)
    expect(backups()).toEqual([])
    expect(calls().filter((call) => !call.startsWith('sudo -n -l '))).toEqual([])
}

describe.skipIf(!hasBash)('the deploy scripts (#2171)', () => {
    beforeAll(() => {
        scratch = mkdtempSync(join(tmpdir(), 'deploy-release-'))
        template = join(scratch, 'template')
        writeFileSync(join(scratch, 'gitconfig'), '[user]\n\tname = Test\n\temail = test@example.com\n[protocol "file"]\n\tallow = always\n[core]\n\tautocrlf = false\n')
        buildTemplate()
    })

    afterAll(() => {
        rmSync(scratch, { recursive: true, force: true, maxRetries: 5 })
    })

    beforeEach(() => {
        root = mkdtempSync(join(scratch, 'case-'))
        home = join(root, 'home')
        mkdirSync(home)
    })

    /** Stand the server up: a clone of `origin` at v1.0.0, installed, with the stub programs. */
    const standUpServer = () => {
        cpSync(template, root, { recursive: true })
        server = join(home, 'site')
        git(home, 'clone', '-q', '../origin', 'site')
        git(server, 'checkout', '-q', 'v1.0.0')
        git(server, '-c', 'protocol.file.allow=always', 'submodule', '--quiet', 'update', '--init')
        writeFileSync(join(server, '.env'), 'APP_URL=https://site.test\n')
        writeFileSync(join(server, 'database.sqlite'), 'rows')
        stubPrograms(join(home, '.local', 'bin'))
    }

    /** Publish v1.3.0, which adds a submodule the Control Panel does not write to. */
    const addFormsRelease = () => {
        const origin = join(root, 'origin')
        git(origin, 'submodule', '--quiet', 'add', '../users', 'forms')
        commit(origin, 'Fourth')
        git(origin, 'tag', 'v1.3.0')
    }

    describe('a deploy that goes through', { timeout: SLOW }, () => {
        beforeEach(standUpServer)

        it('moves the checkout to the tag, runs every step in order and reads the result back', () => {
            const before = head()
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain(`Roll back to: ${before} (v1.0.0)`)
            expect(output).toContain(`Commit: ${at('v1.1.0')} (v1.1.0)`)
            expect(output).toContain('Laravel Framework 13.0.0')
            expect(output).toContain('Home page: 200')
            expect(output).toContain('Control Panel sign-in: 200')
            expect(status).toBe(0)
            expect(head()).toBe(at('v1.1.0'))
            expect(calls().map((call) => call.replace(/ -s -o .* (https)/, ' $1'))).toEqual([
                'sudo -n -l systemctl reload php8.4-fpm',
                'composer install --no-interaction --prefer-dist --optimize-autoloader',
                'npm ci',
                'npm run build',
                'npm run cp:build',
                'php artisan migrate --force',
                'php artisan cache:clear',
                'php artisan config:cache',
                'php artisan route:cache',
                'sudo -n systemctl reload php8.4-fpm',
                'php artisan statamic:stache:clear',
                'php artisan statamic:stache:warm',
                'php artisan statamic:static:clear',
                'php artisan schema-templates:warm-json-ld-cache',
                'php artisan --version',
                'curl https://site.test/',
                'curl https://site.test/cp/auth/login',
            ])
        })

        it('backs up the database and keeps the uncommitted edits in an editable submodule', () => {
            writeFileSync(join(server, 'users/page.md'), 'edited on the server\n')
            writeFileSync(join(server, 'users/new.md'), 'added on the server\n')
            mkdirSync(join(server, 'public/vendor/addon'), { recursive: true })
            writeFileSync(join(server, 'public/vendor/addon/script.js'), '')
            const { status } = deploy('v1.1.0')

            expect(status).toBe(0)
            expect(readFileSync(join(server, 'users/page.md'), 'utf8')).toBe('edited on the server\n')
            const backup = join(home, 'deploy-backups', backups()[0])
            expect(readFileSync(join(backup, 'database.sqlite'), 'utf8')).toBe('rows')
            expect(readFileSync(join(backup, 'users.patch'), 'utf8')).toContain('+edited on the server')
            expect(readFileSync(join(backup, 'users.tar'), 'utf8')).toContain('added on the server')
        })

        it('names an untracked file outside the loaded folders, keeps it and carries on', () => {
            writeFileSync(join(server, 'stray.txt'), 'a detail of the server')
            write(join(server, 'public/stray.txt'), '')
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain('WARNING: git does not track these, and the deploy leaves them alone:\n- public/stray.txt\n- stray.txt\n')
            expect(output).not.toContain('a detail of the server')
            expect(output).toContain('Deployed v1.1.0.')
            expect(status).toBe(0)
            expect(readFileSync(join(server, 'stray.txt'), 'utf8')).toBe('a detail of the server')
        })

        it('says nothing about the files the add-ons publish or a CPU profile', () => {
            write(join(server, 'public/vendor/addon/script.js'), '')
            writeFileSync(join(server, 'CPU.20261219.120000.1.0.001.cpuprofile'), '')
            const { status, output } = deploy('v1.1.0')

            expect(output).not.toContain('WARNING')
            expect(output).not.toContain('public/vendor')
            expect(output).not.toContain('cpuprofile')
            expect(status).toBe(0)
        })

        it('updates the submodules and syncs the asset metadata when the release changed it', () => {
            const { status } = deploy('v1.2.0-rc.1')

            expect(status).toBe(0)
            expect(readFileSync(join(server, 'content/models/assets/one.yml'), 'utf8')).toBe('alt: changed\n')
            expect(calls()).toContain('php artisan assets:sync-from-yaml')
            expect(calls().indexOf('php artisan assets:sync-from-yaml')).toBeLessThan(calls().indexOf('php artisan statamic:stache:clear'))
        })

        it('rolls back to an older release, its submodules and its asset metadata', () => {
            expect(deploy('v1.2.0-rc.1').status).toBe(0)
            rmSync(join(home, 'calls.log'))
            expect(deploy('v1.0.0').status).toBe(0)
            expect(head()).toBe(at('v1.0.0'))
            expect(readFileSync(join(server, 'content/models/assets/one.yml'), 'utf8')).toBe('alt: one\n')
            expect(calls()).toContain('php artisan assets:sync-from-yaml')
        })

        it('leaves nothing behind that stops the next deploy when a rollback drops a submodule', () => {
            addFormsRelease()
            expect(deploy('v1.3.0').status).toBe(0)
            expect(existsSync(join(server, 'forms/page.md'))).toBe(true)
            expect(deploy('v1.0.0').status).toBe(0)
            expect(existsSync(join(server, 'forms/page.md'))).toBe(false)
            expect(deploy('v1.3.0').status).toBe(0)
            expect(existsSync(join(server, 'forms/page.md'))).toBe(true)
        })

        it('does not clear the static cache when static caching is off, which the command refuses', () => {
            writeFileSync(join(home, 'no-static-cache'), '')
            const { status } = deploy('v1.1.0')

            expect(status).toBe(0)
            expect(calls()).not.toContain('php artisan statamic:static:clear')
        })

        it('counts the settings missing from .env and names them only in the log on the server', () => {
            const { output } = deploy('v1.1.0')

            expect(output).toContain('1 setting(s) in .env.example are not in .env.')
            expect(output).not.toContain('NEW_SETTING')
            expect(readFileSync(join(home, 'deploy-backups', backups()[0], 'deploy.log'), 'utf8')).toContain('NEW_SETTING')
        })
    })

    describe('a check that stops the deploy', { timeout: SLOW }, () => {
        beforeEach(standUpServer)

        // The control is the first test above: the same checkout without the change deploys.
        it.each([
            ['an edited file', () => writeFileSync(join(server, 'app.txt'), 'edited\n'), 'app.txt has an uncommitted edit.'],
            ['a staged file', () => { writeFileSync(join(server, 'app.txt'), 'edited\n'); git(server, 'add', 'app.txt') }, 'app.txt has an uncommitted edit.'],
            ['a commit made in a submodule', () => { writeFileSync(join(server, 'users/page.md'), 'edited\n'); commit(join(server, 'users'), 'On the server') }, 'the users submodule is not at the commit the site records.'],
            ['a commit that is not on main', () => { writeFileSync(join(server, 'app.txt'), 'edited\n'); commit(server, 'On the server') }, 'the checkout is at a commit that is not on main.'],
            ['a deploy that is still running', () => writeFileSync(join(home, 'locked'), ''), 'another deploy is still running on the server.'],
            ['a release tag that was moved', () => git(join(root, 'origin'), 'tag', '-f', 'v1.0.0', 'v1.1.0'), 'git fetch failed.'],
            ['no right to reload PHP-FPM', () => writeFileSync(join(home, 'no-sudo'), ''), 'this account may not run: sudo systemctl reload php8.4-fpm'],
            ['an application that does not start', () => writeFileSync(join(home, 'app-broken'), ''), 'the database is not SQLite'],
        ])('stops on %s and changes nothing', (_, arrange, message) => {
            arrange()
            const before = head()
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain(`STOPPED without changing anything: ${message}`)
            expect(status).toBe(1)
            expectUntouched(before)
        })

        // The folders the application loads. Each is tracked in this repository, `lang` included.
        it.each(['app', 'bootstrap', 'config', 'database', 'lang', 'resources', 'routes'])('stops on an untracked file in %s and names it without its contents', (folder) => {
            write(join(server, folder, 'deep/stray one.php'), 'a detail of the server')
            const before = head()
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain('STOPPED without changing anything: git does not track these files')
            expect(output).toContain(`\n- ${folder}/deep/stray one.php\n`)
            expect(output).not.toContain('a detail of the server')
            expect(output).not.toContain('WARNING')
            expect(status).toBe(1)
            expectUntouched(before)
        })

        /** Publish v1.3.0, which adds files at the root, in a new folder and where `notes` can be a file. */
        const addFilesRelease = () => {
            const origin = join(root, 'origin')
            write(join(origin, 'added.txt'), 'release\n')
            write(join(origin, 'public/vendor/addon/script.js'), 'release\n')
            write(join(origin, 'notes/first.txt'), 'release\n')
            commit(origin, 'Fourth')
            git(origin, 'tag', 'v1.3.0')
        }

        it.each([
            ['at the root', 'added.txt', 'added.txt'],
            ['in a folder that is otherwise allowed', 'public/vendor/addon/script.js', 'public/vendor/addon/script.js'],
            ['where the release has a folder', 'notes', 'notes'],
            ['in a folder where the release has a file', 'added.txt/inner.txt', 'added.txt/inner.txt'],
        ])('stops on an untracked file the release would overwrite, %s', (_, path, named) => {
            addFilesRelease()
            write(join(server, path), 'a detail of the server')
            const before = head()
            const { status, output } = deploy('v1.3.0')

            expect(output).toContain(`STOPPED without changing anything: the release would overwrite these files, which git does not track. Move or delete them on the server:\n- ${named}\n`)
            expect(output).not.toContain('a detail of the server')
            expect(status).toBe(1)
            expectUntouched(before)
            expect(readFileSync(join(server, path), 'utf8')).toBe('a detail of the server')
        })

        it('stops on an edit in a submodule the Control Panel does not write to', () => {
            addFormsRelease()
            git(server, 'fetch', '-q', '--tags', 'origin')
            git(server, 'checkout', '-q', 'v1.3.0')
            git(server, 'submodule', '--quiet', 'update', '--init')
            writeFileSync(join(server, 'forms/page.md'), 'edited\n')
            const before = head()
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain('the forms submodule has uncommitted edits.')
            expect(status).toBe(1)
            expectUntouched(before)
        })

        it.each([
            ['v9.0.0', 'v9.0.0 is not on main.'],
            ['v8.0.0', 'v8.0.0 does not exist.'],
            ['main', 'the tag is not a release tag'],
            ["'v1.1.0;touch x'", 'the tag is not a release tag'],
        ])('stops on the tag %s', (tag, message) => {
            const before = head()
            const { status, output } = deploy(tag)

            expect(output).toContain(message)
            expect(status).toBe(1)
            expectUntouched(before)
        })

        it('stops on a directory it cannot open without printing it', () => {
            const { status, output } = deploy('v1.1.0', '/no/such/place')

            expect(output).toContain('the application directory cannot be opened.')
            expect(output).not.toContain('/no/such/place')
            expect(status).toBe(1)
        })
    })

    describe('a step that fails', { timeout: SLOW }, () => {
        beforeEach(standUpServer)

        it('names the step and the commit to roll back to, and prints nothing the program said', () => {
            const before = head()
            writeFileSync(join(home, 'fail'), 'npm ci')
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain('FAILED at: Install the npm packages')
            expect(output.trim().split('\n').at(-2)).toBe(`Roll back to: ${before} (v1.0.0)`)
            expect(output).not.toContain('a detail of the server')
            // 1 and not the program's own 255, which ssh uses for a lost connection
            expect(status).toBe(1)
            expect(calls()).not.toContain('npm run build')
        })

        it('fails when a page does not answer 200', () => {
            writeFileSync(join(home, 'http-status'), '500')
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain('Home page: 500')
            expect(output).toContain('FAILED at: Read the result back')
            expect(status).toBe(1)
        })

        it('fails when the application does not start after the deploy', () => {
            writeFileSync(join(home, 'fail'), 'artisan --version')
            const { status, output } = deploy('v1.1.0')

            expect(output).toContain('FAILED at: Read the result back')
            expect(status).toBe(1)
        })

        it('puts the old asset metadata back when a deploy failed after syncing its own', () => {
            writeFileSync(join(home, 'http-status'), '500')
            deploy('v1.2.0-rc.1')
            expect(calls()).toContain('php artisan assets:sync-from-yaml')
            rmSync(join(home, 'calls.log'))
            rmSync(join(home, 'http-status'))

            expect(deploy('v1.0.0').status).toBe(0)
            expect(calls()).toContain('php artisan assets:sync-from-yaml')
        })

        it('still names the commit that was serving when the deploy is tried again', () => {
            const before = head()
            writeFileSync(join(home, 'fail'), 'npm ci')
            deploy('v1.2.0-rc.1')
            rmSync(join(home, 'fail'))
            const { status, output } = deploy('v1.2.0-rc.1')

            expect(output).toContain(`The last deploy did not finish. It started from ${before}.`)
            expect(output).toContain(`Roll back to: ${before} (v1.0.0)`)
            expect(status).toBe(0)
            // Synced on the second try although the checkout was already at the release
            expect(calls()).toContain('php artisan assets:sync-from-yaml')
            expect(deploy('v1.2.0-rc.1').output).not.toContain('The last deploy did not finish.')
        })

        it('rolls back when the deploy stopped between the release and its submodules', () => {
            writeFileSync(join(home, 'fail'), 'composer install')
            deploy('v1.2.0-rc.1')
            git(join(server, 'content'), 'checkout', '-q', 'HEAD~1')
            rmSync(join(home, 'fail'))
            writeFileSync(join(home, 'app-broken'), '')
            const { status, output } = deploy('v1.0.0')

            expect(status).toBe(0)
            expect(output).toContain('the database is not backed up again.')
            expect(head()).toBe(at('v1.0.0'))
            expect(calls()).toContain('php artisan schema-templates:warm-json-ld-cache')
        })
    })

    describe('the script that connects', () => {
        const values = {
            DEPLOY_HOST: 'host.invalid',
            DEPLOY_KNOWN_HOSTS: 'host.invalid ssh-ed25519 AAAA',
            DEPLOY_USER: 'someone',
            DEPLOY_PATH: '/a folder/site',
            DEPLOY_SSH_KEY: 'a key',
            DEPLOY_TAG: 'v1.1.0',
        }

        const connect = (extra = {}, ssh = 'cat > "$HOME/ssh-input"\nprintf "%s\\n" "$@" > "$HOME/ssh-arguments"\n') => {
            stub(join(home, 'bin'), 'ssh', ssh)
            const result = spawnSync(BASH, ['-c', 'PATH="$HOME/bin:$PATH" exec bash "$SCRIPT"'], {
                cwd: home,
                env: environment({ ...values, SCRIPT: RUNNER_SCRIPT.replaceAll('\\', '/'), ...extra }),
                encoding: 'utf8',
            })

            return { status: result.status, output: result.stdout + result.stderr }
        }

        it('connects with every value set, and prints none of them', () => {
            const { status, output } = connect()

            expect(output).toBe('')
            expect(status).toBe(0)
            const sent = readFileSync(join(home, 'ssh-arguments'), 'utf8')
            expect(sent).toContain('StrictHostKeyChecking=yes')
            expect(sent).toMatch(/^-i\n.+\/key$/m)
            expect(sent).toMatch(/^UserKnownHostsFile=.+\/known_hosts$/m)
            expect(readFileSync(join(home, 'ssh-input'), 'utf8')).toBe(readFileSync(SERVER_SCRIPT, 'utf8'))
            expect(sent).toContain('bash -s -- v1.1.0 /a\\ folder/site')
        })

        it.each(SECRETS)('fails without %s, names it and does not connect', (name) => {
            const { status, output } = connect({ [name]: '' })

            expect(output).toBe(`::error::The test-server environment has no ${name} secret.\n`)
            expect(status).toBe(1)
            expect(existsSync(join(home, 'ssh-arguments'))).toBe(false)
        })

        it('names every missing secret at once', () => {
            const { output } = connect(Object.fromEntries(SECRETS.map((name) => [name, ''])))

            for (const name of SECRETS) {
                expect(output).toContain(`no ${name} secret`)
            }
        })

        it('refuses a value that is not a release tag', () => {
            const { status, output } = connect({ DEPLOY_TAG: 'main' })

            expect(output).toContain('The tag is not a release tag')
            expect(status).toBe(1)
            expect(existsSync(join(home, 'ssh-arguments'))).toBe(false)
        })

        it.each([
            ['Host key verification failed.', "does not match DEPLOY_KNOWN_HOSTS"],
            ['someone@host.invalid: Permission denied (publickey).', 'refused DEPLOY_SSH_KEY'],
            ['ssh: connect to host host.invalid port 22: Connection refused', 'did not answer'],
            ['Connection to 192.0.2.1 closed.', 'failed or was cut off'],
        ])('reports "%s" without the server detail in it', (message, reported) => {
            const { status, output } = connect({}, `cat > /dev/null\necho '${message}' >&2\nexit 255\n`)

            expect(output).toContain(reported)
            expect(output).not.toContain(message)
            expect(status).toBe(1)
        })

        it('fails when the script on the server fails', () => {
            const { status, output } = connect({}, 'cat > /dev/null\nexit 1\n')

            expect(output).toContain('::error::The deploy failed.')
            expect(status).toBe(1)
        })
    })
})

describe('the deploy workflow (#2171)', () => {
    const workflow = readFileSync(WORKFLOW, 'utf8').replaceAll('\r\n', '\n')

    it('starts on a published release and by hand with a tag', () => {
        expect(workflow).toContain('\non:\n  release:\n    types: [published]\n  workflow_dispatch:\n    inputs:\n      tag:\n')
        expect(workflow).toContain('DEPLOY_TAG: ${{ github.event.release.tag_name || inputs.tag }}')
    })

    it('has one job, which waits on the environment', () => {
        const jobs = workflow.slice(workflow.indexOf('\njobs:\n'))

        expect(jobs.match(/^ {2}\w+:$/gm)).toEqual(['  deploy:'])
        expect(jobs).toContain('\n    environment: test-server\n')
    })

    it('takes every required value from a secret', () => {
        for (const name of SECRETS) {
            expect(workflow).toContain(`${name}: \${{ secrets.${name} }}`)
            expect(readFileSync(RUNNER_SCRIPT, 'utf8')).toContain(name)
        }
    })

    it('puts no expression in a shell command', () => {
        expect(workflow.match(/^\s+run: .*$/gm)).toEqual(['        run: bash scripts/deploy-test-server.sh'])
    })
})
