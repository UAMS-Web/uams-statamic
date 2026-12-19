import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { spawnSync } from 'node:child_process'
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { addTestAutoload, compareTrees, featureFiles, packageRepository, replaceTrees, runFiles, splitFiles, syncedEntries, syncPackage, TIMINGS_FILE } from './package-host-tests.mjs'

const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '..')
const lock = JSON.parse(readFileSync(join(repoRoot, 'composer.lock'), 'utf8'))
const workflow = readFileSync(join(repoRoot, '.github', 'workflows', 'package-host-tests.yml'), 'utf8').replaceAll('\r\n', '\n')
const IMPORTER = 'uams-web/aether-wordpress-importer'

let scratch

beforeEach(() => {
    scratch = mkdtempSync(join(tmpdir(), 'package-host-tests-'))
})

afterEach(() => {
    rmSync(scratch, { recursive: true, force: true })
})

/** Writes a tree of files under the scratch directory and returns its root. */
const tree = (name, files) => {
    const root = join(scratch, name)

    for (const [path, text] of Object.entries(files)) {
        mkdirSync(dirname(join(root, path)), { recursive: true })
        writeFileSync(join(root, path), text)
    }

    return root
}

/** Runs the script the way the workflow does. */
const cli = (args, env) => spawnSync('node', [join(repoRoot, 'scripts', 'package-host-tests.mjs'), ...args], {
    encoding: 'utf8',
    env: { ...process.env, GITHUB_OUTPUT: '', GITHUB_STEP_SUMMARY: '', ...env },
})

describe('finding the package (#2170)', () => {
    it('reads the repository of every uams-web dependency in the lock', () => {
        const names = [...lock.packages, ...lock['packages-dev']].map(({ name }) => name).filter((name) => name.startsWith('uams-web/'))

        expect(names).toContain(IMPORTER)
        names.forEach((name) => expect(packageRepository(lock, name)).toBe(`UAMS-Web/${name.slice('uams-web/'.length)}`))
    })

    it.each(['uams-web/not-installed', 'statamic/cms', ''])('refuses %j, which is not a uams-web dependency', (name) => {
        const { status, stderr } = cli(['repository'], { PACKAGE: name })

        expect(status).toBe(1)
        expect(stderr).toContain(`"${name}" is not a uams-web/* dependency`)
    })

    it('refuses a dependency installed from somewhere else', () => {
        const other = { packages: [{ name: 'uams-web/nomad', source: { url: 'https://github.com/starfleet/nomad.git' } }], 'packages-dev': [] }

        expect(() => packageRepository(other, 'uams-web/nomad')).toThrow('names no UAMS-Web repository')
    })

    it.each([
        ['no Feature directory', { 'tests/Unit/KirkTest.php': '' }],
        ['only support files there', { 'tests/Feature/ImportTestCase.php': '' }],
    ])('refuses a package with %s', (_, files) => {
        const { status, stderr } = cli(['split', `--source=${tree('ref', files)}`], { PACKAGE: IMPORTER })

        expect(status).toBe(1)
        expect(stderr).toContain(`"${IMPORTER}" has no host tests at this ref`)
    })
})

describe('splitting the files (#2169)', () => {
    const files = Array.from({ length: 35 }, (_, index) => `Deck${String(index).padStart(2, '0')}Test.php`)
    const landed = (shards) => shards.flatMap((shard) => shard.files).sort()

    it.each([
        ['no recorded times', {}],
        ['some recorded times', { 'Deck03Test.php': 900, 'Deck07Test.php': 0, 'Deck08Test.php': 40, 'RemovedTest.php': 70 }],
        ['every time zero', Object.fromEntries(files.map((file) => [file, 0]))],
    ])('puts every file in exactly one of 8 shards with %s', (_, timings) => {
        const shards = splitFiles(files, timings)

        expect(shards.map(({ number }) => number)).toEqual([1, 2, 3, 4, 5, 6, 7, 8])
        expect(shards.every((shard) => shard.files.length > 0)).toBe(true)
        expect(landed(shards)).toEqual(files)

        // Control: the comparison above fails when one file is dropped
        shards[0].files.pop()
        expect(landed(shards)).not.toEqual(files)
    })

    it('gives the slowest file a shard to itself when it outweighs the rest', () => {
        const shards = splitFiles(['KirkTest.php', 'SpockTest.php', 'SuluTest.php'], { 'KirkTest.php': 5, 'SpockTest.php': 100, 'SuluTest.php': 5 }, 2)

        expect(shards.map((shard) => shard.files)).toEqual([['SpockTest.php'], ['KirkTest.php', 'SuluTest.php']])
    })

    it('makes no empty shard for a package with few files', () => {
        expect(splitFiles(['KirkTest.php'])).toEqual([{ number: 1, files: ['KirkTest.php'] }])
    })

    it('writes the split the test jobs read', () => {
        const output = join(scratch, 'output')
        const source = tree('ref', { 'tests/Feature/KirkTest.php': '', 'tests/Feature/Nested/SpockTest.php': '', 'tests/Feature/ImportTestCase.php': '' })

        expect(featureFiles(source, IMPORTER)).toEqual(['KirkTest.php', 'Nested/SpockTest.php'])
        expect(cli(['split', `--source=${source}`], { PACKAGE: IMPORTER, GITHUB_OUTPUT: output }).status).toBe(0)
        expect(landed(JSON.parse(readFileSync(output, 'utf8').replace('shards=', '')))).toEqual(['KirkTest.php', 'Nested/SpockTest.php'])
    })

    it('reads recorded times as whole seconds by file, for installed packages only', () => {
        for (const [name, times] of Object.entries(JSON.parse(readFileSync(join(repoRoot, TIMINGS_FILE), 'utf8')))) {
            expect(() => packageRepository(lock, name)).not.toThrow()
            expect(Object.entries(times).filter(([file, seconds]) => !file.endsWith('Test.php') || !Number.isInteger(seconds))).toEqual([])
        }
    })
})

describe('replacing the vendored package (#2167)', () => {
    const REF = { 'composer.json': '{"ref":1}', 'src/Enterprise.php': 'ref', 'tests/Feature/KirkTest.php': 'ref', 'data/Forms/Spock.php': 'ref' }
    const ENTRIES = ['composer.json', 'data', 'src', 'tests']

    it('leaves exactly the files of the ref', () => {
        const source = tree('ref', REF)
        const target = tree('vendor', { 'composer.json': '{}', 'REMOVED.md': 'old', 'src/Enterprise.php': 'old', 'src/Removed.php': 'old', 'lang/Removed.php': 'old' })
        expect(compareTrees(source, target, ENTRIES)).not.toEqual([])

        replaceTrees(source, target, ENTRIES)

        expect(compareTrees(source, target, ENTRIES)).toEqual([])
        expect(readFileSync(join(target, 'src/Enterprise.php'), 'utf8')).toBe('ref')
    })

    it('reports a missing, a different and an extra file', () => {
        const source = tree('ref', { ...REF, 'data/Missing.php': 'ref' })
        const target = tree('vendor', { ...REF, 'composer.json': '{}', 'src/Enterprise.php': 'reF', 'EXTRA.md': 'old', 'lang/Extra.php': 'old' })

        expect(compareTrees(source, target, ENTRIES)).toEqual([
            'different: composer.json',
            'missing: data/Missing.php',
            'different: src/Enterprise.php',
            'not in the ref: EXTRA.md',
            'not in the ref: lang/Extra.php',
        ])
    })

    it('refuses a target where the package is not installed', () => {
        expect(() => replaceTrees(tree('ref', REF), join(scratch, 'absent'), ENTRIES)).toThrow('No installed package')
    })

    it.each([
        ['a list of what to leave out', '/docs/ export-ignore\n/scripts export-ignore\n/tests/ export-ignore\n/.gitattributes export-ignore\n/pint.json export-ignore\n'],
        ['a list of what to keep', '/* export-ignore\n/.* export-ignore\n/src -export-ignore\n/data -export-ignore\n'],
    ])('takes what the package ships, its tests and its composer.json, from %s', (_, attributes) => {
        const source = tree('ref', { ...REF, '.gitattributes': attributes, 'docs/Log.md': '', 'scripts/warp.mjs': '', 'pint.json': '{}' })
        expect(spawnSync('git', ['init', '-q', source]).status).toBe(0)

        expect(syncedEntries(source)).toEqual(ENTRIES)
    })

    it('autoloads the tests of the package beside the ones already there', () => {
        const host = { 'autoload-dev': { 'psr-4': { 'Tests\\': 'tests/' } } }
        const own = { 'autoload-dev': { 'psr-4': { 'Aether\\Tests\\': 'tests/' }, files: ['tests/helpers.php'] } }

        expect(addTestAutoload(host, own, 'vendor/uams-web/aether')).toEqual({
            'autoload-dev': {
                'psr-4': { 'Tests\\': 'tests/', 'Aether\\Tests\\': ['vendor/uams-web/aether/tests/'] },
                files: ['vendor/uams-web/aether/tests/helpers.php'],
            },
        })
    })
})

describe('applying the settings of the ref (#2180)', () => {
    const NAME = 'uams-web/aether'
    const released = { autoload: { 'psr-4': { 'Aether\\': 'src/' } }, extra: { laravel: { providers: ['Aether\\Kirk'] } } }
    const other = { name: 'uams-web/nomad', autoload: { 'psr-4': { 'Nomad\\': 'src/' } } }
    const read = (root, path) => JSON.parse(readFileSync(join(root, path), 'utf8'))

    /** An application with the released package installed, and a checkout of the ref beside it. */
    const sync = (packageJson, packages = [other, { name: NAME, version: 'v1.0.0', ...released }]) => {
        const source = tree('ref', { 'composer.json': JSON.stringify(packageJson), 'src/Kirk.php': '' })
        expect(spawnSync('git', ['init', '-q', source]).status).toBe(0)
        const root = tree('app', {
            'composer.json': '{}',
            'vendor/composer/installed.json': JSON.stringify({ packages, dev: true }),
            [`vendor/${NAME}/composer.json`]: JSON.stringify(released),
            'bootstrap/cache/packages.php': '',
            'bootstrap/cache/services.php': '',
            'bootstrap/cache/addons.php': '',
            'bootstrap/cache/.gitignore': '*',
        })
        syncPackage(root, source, NAME)

        return root
    }

    it('gives Composer the autoloading and discovery settings of the ref, for that package only', () => {
        const ref = { autoload: { 'psr-4': { 'Aether\\Warp\\': 'warp/' }, files: ['src/helpers.php'] }, extra: { laravel: { providers: ['Aether\\Spock'] } } }
        const root = sync(ref)

        expect(read(root, 'vendor/composer/installed.json')).toEqual({ packages: [other, { name: NAME, version: 'v1.0.0', ...ref }], dev: true })
        expect(read(root, `vendor/${NAME}/composer.json`)).toEqual(ref)
    })

    it('drops a setting the ref removed', () => {
        expect(read(sync({ autoload: released.autoload }), 'vendor/composer/installed.json').packages[1]).not.toHaveProperty('extra')
    })

    it('removes the package lists cached from the installed release', () => {
        const root = sync(released)

        expect(['packages', 'services', 'addons'].filter((name) => existsSync(join(root, 'bootstrap/cache', `${name}.php`)))).toEqual([])
        expect(existsSync(join(root, 'bootstrap/cache/.gitignore'))).toBe(true)
    })

    it('fails when Composer has no record of the package', () => {
        expect(() => sync(released, [other])).toThrow(`installed.json does not list "${NAME}"`)
    })

    it('is followed by a new autoloader in the workflow', () => {
        expect(workflow).toMatch(/package-host-tests\.mjs sync --source=\S+\n +composer dump-autoload /)
    })
})

describe('running the files (#2167)', () => {
    const run = (files, status) => {
        const calls = []
        let summary = ''
        const failed = runFiles({
            files,
            packageDir: 'vendor/uams-web/aether',
            php: (argv, env) => {
                calls.push({ command: argv.join(' '), env })
                return status(argv)
            },
            report: (markdown) => { summary += markdown },
            now: () => 0,
        })

        return { calls, failed, summary }
    }

    it('seeds before each file', () => {
        const { calls, failed } = run(['KirkTest.php', 'Nested/SpockTest.php'], () => 0)

        expect(failed).toEqual([])
        expect(calls.map(({ command }) => command)).toEqual([
            'artisan test:seed-stache',
            'artisan test vendor/uams-web/aether/tests/Feature/KirkTest.php --compact',
            'artisan test:seed-stache',
            'artisan test vendor/uams-web/aether/tests/Feature/Nested/SpockTest.php --compact',
        ])
        expect(calls[0].env).toEqual({ APP_ENV: 'testing', DB_DATABASE: ':memory:' })
    })

    it('runs the remaining files after a failure and reports it', () => {
        const { failed, summary } = run(['KirkTest.php', 'SpockTest.php'], (argv) => (argv[2]?.endsWith('KirkTest.php') ? 1 : 0))

        expect(failed).toEqual(['KirkTest.php'])
        expect(summary).toContain('| `KirkTest.php` | failed | 0 |')
        expect(summary).toContain('| `SpockTest.php` | passed | 0 |')
    })

    // spawnSync reports a null status when the process was killed or never started.
    it('counts a process that returned no status as failed', () => {
        expect(run(['KirkTest.php'], (argv) => (argv[1] === 'test' ? null : 0)).failed).toEqual(['KirkTest.php'])
    })

    it('fails a file whose seed failed without running it', () => {
        const { calls, failed } = run(['KirkTest.php'], () => 1)

        expect(failed).toEqual(['KirkTest.php'])
        expect(calls).toHaveLength(1)
    })

    it('refuses to pass when there is nothing to run', () => {
        expect(() => run([], () => 0)).toThrow('no files to run')
    })
})

describe('the workflow file', () => {
    const code = workflow.replace(/^\s*#.*$/gm, '')

    it('starts only by hand', () => {
        const triggers = workflow.match(/^on:\n((?: .*\n|\n)+)/m)[1]

        expect(triggers.match(/^ {2}\S+/gm)).toEqual(['  workflow_dispatch:'])
    })

    it('uses one existing secret, in the submodule step, before the package is checked out', () => {
        const job = code.slice(code.indexOf('\n  feature:'))

        expect(code.match(/secrets\.\w+/g)).toEqual(['secrets.COMPOSER_AUTH_TOKEN'])
        expect(job.indexOf('secrets.')).toBeGreaterThan(job.indexOf('Check out the content, users and forms submodules'))
        expect(job.indexOf('secrets.')).toBeLessThan(job.indexOf('Set up PHP and Composer'))
        expect(job.indexOf('Set up PHP and Composer')).toBeLessThan(job.indexOf('Check out the package at the resolved commit'))
    })

    it('names the run after the package and ref, and the test jobs after the commit', () => {
        expect(workflow).toMatch(/^run-name: .*\$\{\{ inputs\.package \}\} at \$\{\{ inputs\.ref \}\}$/m)
        expect(workflow).toMatch(/^ {4}name: Shard .*\$\{\{ needs\.plan\.outputs\.commit \}\}$/m)
    })

    it('passes what was typed to a shell only through the environment', () => {
        const uses = code.split('\n').filter((line) => line.includes('inputs.')).map((line) => line.trim().split(':')[0])

        expect(new Set(uses)).toEqual(new Set(['run-name', 'PACKAGE', 'REF']))
    })

    it('runs every shard to its end and fails the result when any did not succeed', () => {
        expect(code).toContain('fail-fast: false')
        expect(code).toContain('needs: [plan, feature]\n    if: always()')
        expect(code).toContain('[ "$PLAN" = success ] && [ "$SHARDS" = success ]')
    })
})
