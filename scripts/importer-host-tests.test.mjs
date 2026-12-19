import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { compareTrees, PACKAGE_DIR, replaceTrees, runFeatureFiles } from './importer-host-tests.mjs'

const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '..')
const workflow = readFileSync(join(repoRoot, '.github', 'workflows', 'importer-host-tests.yml'), 'utf8').replaceAll('\r\n', '\n')

let scratch

beforeEach(() => {
    scratch = mkdtempSync(join(tmpdir(), 'importer-host-tests-'))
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

const REF = { 'src/Enterprise.php': 'ref', 'tests/Feature/KirkTest.php': 'ref', 'data/Forms/Spock.php': 'ref' }
const RELEASE = { 'composer.json': '{}', 'src/Enterprise.php': 'old', 'src/Removed.php': 'old', 'data/Forms/Spock.php': 'old' }

describe('replacing the vendored importer (#2167)', () => {
    it('leaves exactly the files of the ref', () => {
        const source = tree('ref', REF)
        const target = tree('vendor', RELEASE)

        replaceTrees(source, target)

        expect(compareTrees(source, target)).toEqual([])
        expect(readFileSync(join(target, 'src/Enterprise.php'), 'utf8')).toBe('ref')
    })

    it('reports a missing, a different and an extra file', () => {
        const source = tree('ref', { ...REF, 'data/Missing.php': 'ref' })
        const target = tree('vendor', { ...REF, 'src/Enterprise.php': 'reF', 'tests/Extra.php': 'old' })

        expect(compareTrees(source, target)).toEqual([
            'different: src/Enterprise.php',
            'not in the ref: tests/Extra.php',
            'missing: data/Missing.php',
        ])
    })

    it('refuses a ref without one of the directories, before removing anything', () => {
        const source = tree('ref', { 'src/Enterprise.php': 'ref', 'tests/KirkTest.php': 'ref' })
        const target = tree('vendor', RELEASE)

        expect(() => replaceTrees(source, target)).toThrow('has no data/ directory')
        expect(readFileSync(join(target, 'src/Removed.php'), 'utf8')).toBe('old')
    })

    it('refuses a target where the importer is not installed', () => {
        expect(() => replaceTrees(tree('ref', REF), join(scratch, 'absent'))).toThrow('No installed importer')
    })
})

describe('running the Feature files (#2167)', () => {
    const run = (files, status) => {
        const calls = []
        const root = tree('app', Object.fromEntries(files.map((file) => [`${PACKAGE_DIR}/tests/Feature/${file}`, ''])))
        let summary = ''
        const failed = runFeatureFiles({
            root,
            php: (argv, env) => {
                calls.push({ command: argv.join(' '), env })
                return status(argv, calls)
            },
            report: (markdown) => { summary += markdown },
            now: () => 0,
        })

        return { calls, failed, summary }
    }

    it('seeds before each test file and skips the support files', () => {
        const { calls, failed } = run(['KirkTest.php', 'Nested/SpockTest.php', 'ImportTestCase.php'], () => 0)

        expect(failed).toEqual([])
        expect(calls.map(({ command }) => command)).toEqual([
            'artisan test:seed-stache',
            `artisan test ${PACKAGE_DIR}/tests/Feature/KirkTest.php --compact`,
            'artisan test:seed-stache',
            `artisan test ${PACKAGE_DIR}/tests/Feature/Nested/SpockTest.php --compact`,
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
        expect(() => run(['ImportTestCase.php'], () => 0)).toThrow('No test files')
    })
})

describe('the workflow file (#2167)', () => {
    it('starts only by hand', () => {
        const triggers = workflow.match(/^on:\n((?: .*\n|\n)+)/m)[1]

        expect(triggers.match(/^ {2}\S+/gm)).toEqual(['  workflow_dispatch:'])
    })

    it('uses one existing secret, in the submodule step, before the importer is checked out', () => {
        const code = workflow.replace(/^\s*#.*$/gm, '')

        expect(code.match(/secrets\.\w+/g)).toEqual(['secrets.COMPOSER_AUTH_TOKEN'])
        expect(code.indexOf('secrets.')).toBeGreaterThan(code.indexOf('Check out the content, users and forms submodules'))
        expect(code.indexOf('secrets.')).toBeLessThan(code.indexOf('repository: UAMS-Web/aether-wordpress-importer'))
    })

    it('names the run after the ref and the test job after the commit', () => {
        expect(workflow).toMatch(/^run-name: .*\$\{\{ inputs\.importer_ref \}\}$/m)
        expect(workflow).toMatch(/^ {4}name: .*\$\{\{ needs\.resolve\.outputs\.commit \}\}$/m)
    })

    it('never puts the typed ref into a shell script', () => {
        const uses = workflow.split('\n').filter((line) => line.includes('inputs.importer_ref'))

        expect(uses.map((line) => line.trim().split(':')[0])).toEqual(['run-name', 'IMPORTER_REF'])
    })
})
