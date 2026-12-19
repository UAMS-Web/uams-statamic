// Runs the importer package's host-bound Feature tests inside this application (#2167).
//
//   node scripts/importer-host-tests.mjs sync --source=<importer checkout>
//   node scripts/importer-host-tests.mjs run
//
// `sync` replaces the vendored importer's src/, tests/ and data/ with the checkout's copies, then
// compares the two trees byte for byte and exits 1 on any difference. The whole directories are
// replaced, never only the changed files: the vendored release lags the importer's `main`, so a
// partial copy is a tree that matches no commit, and it keeps files the ref deleted.
//
// `run` takes tests/Feature one file at a time, rebuilding the Stache seed before each, because
// imports leave entries and terms in the content mirror that the next file would see. Every file
// runs even after one fails, and the exit status is 1 when any failed.
//
// Used by .github/workflows/importer-host-tests.yml. It overwrites vendor/, so do not run it in a
// checkout you are working in.

import { spawnSync } from 'node:child_process'
import { appendFileSync, cpSync, existsSync, readdirSync, readFileSync, rmSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

export const PACKAGE_DIR = 'vendor/uams-web/aether-wordpress-importer'

/** The directories the host loads: the two the package ships, and its tests. */
export const SYNCED = ['src', 'tests', 'data']

/** Every file under `dir`, as sorted `/`-separated paths relative to it. */
export function listFiles(dir) {
    return readdirSync(dir, { recursive: true, withFileTypes: true })
        .filter((entry) => !entry.isDirectory())
        .map((entry) => join(entry.parentPath, entry.name).slice(dir.length + 1).replaceAll('\\', '/'))
        .sort()
}

/** One line for each file that is missing, extra or different in `target`. */
export function compareTrees(source, target) {
    const differences = []

    for (const dir of SYNCED) {
        const expected = listFiles(join(source, dir))
        const actual = new Set(listFiles(join(target, dir)))

        if (expected.length === 0) {
            differences.push(`empty in the ref: ${dir}/`)
        }

        for (const file of expected) {
            if (!actual.delete(file)) {
                differences.push(`missing: ${dir}/${file}`)
            } else if (!readFileSync(join(source, dir, file)).equals(readFileSync(join(target, dir, file)))) {
                differences.push(`different: ${dir}/${file}`)
            }
        }

        for (const file of actual) {
            differences.push(`not in the ref: ${dir}/${file}`)
        }
    }

    return differences
}

/** Replaces the synced directories of `target` with those of `source`. */
export function replaceTrees(source, target) {
    for (const dir of SYNCED) {
        if (!existsSync(join(source, dir))) {
            throw new Error(`The importer ref has no ${dir}/ directory`)
        }
    }

    if (!existsSync(join(target, 'composer.json'))) {
        throw new Error(`No installed importer at ${target}`)
    }

    for (const dir of SYNCED) {
        rmSync(join(target, dir), { recursive: true, force: true })
        cpSync(join(source, dir), join(target, dir), { recursive: true })
    }
}

/**
 * Runs each Feature file and returns the ones that failed.
 *
 * `php` runs one PHP command and returns its exit status; `report` receives the Markdown summary
 * as it grows, so a run stopped at its time limit still shows the files it finished.
 */
export function runFeatureFiles({ root, php, report, now = Date.now }) {
    const dir = `${PACKAGE_DIR}/tests/Feature`
    const files = listFiles(join(root, dir)).filter((file) => file.endsWith('Test.php'))

    if (files.length === 0) {
        throw new Error(`No test files under ${dir}`)
    }

    const failed = []
    report(`${files.length} Feature files.\n\n| File | Result | Seconds |\n| --- | --- | --- |\n`)

    for (const file of files) {
        const started = now()
        let result = 'passed'

        if (php(['artisan', 'test:seed-stache'], { APP_ENV: 'testing', DB_DATABASE: ':memory:' }) !== 0) {
            result = 'failed (Stache seed)'
        } else if (php(['artisan', 'test', `${dir}/${file}`, '--compact'], {}) !== 0) {
            result = 'failed'
        }

        if (result !== 'passed') {
            failed.push(file)
        }

        report(`| \`${file}\` | ${result} | ${Math.round((now() - started) / 1000)} |\n`)
    }

    return failed
}

function main([command, ...args]) {
    const root = join(dirname(fileURLToPath(import.meta.url)), '..')
    const target = join(root, PACKAGE_DIR)

    if (command === 'sync') {
        const source = args.find((arg) => arg.startsWith('--source='))?.slice('--source='.length)

        if (!source) {
            throw new Error('sync needs --source=<importer checkout>')
        }

        replaceTrees(source, target)
        const differences = compareTrees(source, target)

        if (differences.length > 0) {
            console.error(`::error::The vendored importer does not match the ref:\n${differences.join('\n')}`)
            return 1
        }

        const count = SYNCED.reduce((sum, dir) => sum + listFiles(join(target, dir)).length, 0)
        console.log(`The vendored importer matches the ref: ${count} files compared in ${SYNCED.join(', ')}.`)
        return 0
    }

    if (command === 'run') {
        const failed = runFeatureFiles({
            root,
            php: (argv, env) => {
                console.log(`\n> php ${argv.join(' ')}`)
                return spawnSync('php', argv, { cwd: root, env: { ...process.env, ...env }, stdio: 'inherit' }).status
            },
            report: (markdown) => {
                if (process.env.GITHUB_STEP_SUMMARY) {
                    appendFileSync(process.env.GITHUB_STEP_SUMMARY, markdown)
                }
            },
        })

        if (failed.length > 0) {
            console.error(`::error::${failed.length} importer Feature file(s) failed: ${failed.join(', ')}`)
            return 1
        }

        console.log('Every importer Feature file passed.')
        return 0
    }

    throw new Error('Usage: importer-host-tests.mjs sync --source=<importer checkout> | run')
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    process.exitCode = main(process.argv.slice(2))
}
