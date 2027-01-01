// Runs a `uams-web/*` package's host-bound Feature tests inside this application (#2167, #2169,
// #2170). Used by .github/workflows/package-host-tests.yml, one command per step. PACKAGE names
// the Composer package, and results go to GITHUB_OUTPUT and GITHUB_STEP_SUMMARY.
//
//   repository               find the package's GitHub repository in composer.lock
//   split --source=<dir>     split the ref's tests/Feature files into shards
//   sync --source=<dir>      replace the vendored package with the ref's files and compare them
//   run                      run the files named in FILES, a JSON list
//
// `sync` replaces the whole package, never only the changed files: the installed release lags the
// package's `main`, so a partial copy is a tree that matches no commit, and it keeps files the ref
// deleted. It also gives Composer, Laravel and Statamic the ref's autoloading and discovery settings
// (#2180), which take effect at the next `composer dump-autoload`. Dependencies stay the installed
// ones. It overwrites vendor/ and composer.json, so do not run it in a checkout you work in.
//
// `run` takes one file at a time and rebuilds the Stache seed before each, because a test can leave
// entries and terms in the content mirror that the next file would see.

import { spawnSync } from 'node:child_process'
import { appendFileSync, cpSync, existsSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { isMainModule } from './gate-process.mjs'

export const SHARDS = 8

/** Where every package keeps the tests that extend this application's `Tests\TestCase`. */
export const FEATURE_DIR = 'tests/Feature'

/** Seconds per file from an earlier run, by package. A file it does not list is still run. */
export const TIMINGS_FILE = '.github/package-host-test-timings.json'

const readJson = (path) => JSON.parse(readFileSync(path, 'utf8'))

/** The `owner/name` of the repository composer.lock installs the package from. */
export function packageRepository(lock, name) {
    const found = [...lock.packages, ...lock['packages-dev']].find((entry) => entry.name === name)

    if (!name.startsWith('uams-web/') || !found) {
        throw new Error(`"${name}" is not a uams-web/* dependency in composer.lock`)
    }

    const repository = found.source?.url?.match(/^https:\/\/github\.com\/(UAMS-Web\/[\w.-]+?)(?:\.git)?$/)?.[1]

    if (!repository) {
        throw new Error(`composer.lock names no UAMS-Web repository for "${name}"`)
    }

    return repository
}

/** Every file under `dir`, as sorted `/`-separated paths relative to it. */
export function listFiles(dir) {
    return readdirSync(dir, { recursive: true, withFileTypes: true })
        .filter((entry) => !entry.isDirectory())
        .map((entry) => join(entry.parentPath, entry.name).slice(join(dir).length + 1).replaceAll('\\', '/'))
        .sort()
}

/** The test files under the ref's tests/Feature, relative to it. */
export function featureFiles(source, name) {
    const dir = join(source, FEATURE_DIR)
    const files = existsSync(dir) ? listFiles(dir).filter((file) => file.endsWith('Test.php')) : []

    if (files.length === 0) {
        throw new Error(`"${name}" has no host tests at this ref: no *Test.php file under ${FEATURE_DIR}`)
    }

    return files
}

/**
 * Splits the files into at most `count` shards of similar run time.
 *
 * The slowest file goes first, each to the shard with the least time so far. A file with no
 * recorded time counts as the median one, and equal times keep the order of the file names.
 */
export function splitFiles(files, timings = {}, count = SHARDS) {
    const known = files.map((file) => timings[file]).filter(Number.isFinite).sort((a, b) => a - b)
    const median = known[Math.floor(known.length / 2)] ?? 1

    // At least one second, so a file recorded as 0 still counts and no shard stays empty
    const seconds = (file) => Math.max(1, Number.isFinite(timings[file]) ? timings[file] : median)

    const shards = Array.from({ length: Math.min(count, files.length) }, (_, index) => ({ number: index + 1, files: [] }))
    const totals = shards.map(() => 0)

    for (const file of [...files].sort().sort((a, b) => seconds(b) - seconds(a))) {
        const index = totals.indexOf(Math.min(...totals))
        shards[index].files.push(file)
        totals[index] += seconds(file)
    }

    return shards
}

/** The root files and directories Composer would install from the checkout, plus its tests. */
export function syncedEntries(source) {
    // The trailing slash is what makes a directory-only pattern such as `/docs/` apply
    const paths = readdirSync(source, { withFileTypes: true })
        .filter((entry) => entry.name !== '.git')
        .map((entry) => (entry.isDirectory() ? `${entry.name}/` : entry.name))

    const { status, stdout } = spawnSync('git', ['-C', source, 'check-attr', 'export-ignore', '--', ...paths], { encoding: 'utf8' })

    if (status !== 0) {
        throw new Error(`git could not read the export rules of ${source}`)
    }

    const excluded = new Set([...stdout.matchAll(/^(.+): export-ignore: set\r?$/gm)].map((match) => match[1]))

    return paths
        .filter((path) => ['tests/', 'composer.json'].includes(path) || !excluded.has(path))
        .map((path) => path.replace(/\/$/, ''))
        .sort()
}

/** Replaces everything in `target` with the given entries of `source`. */
export function replaceTrees(source, target, entries) {
    if (!existsSync(join(target, 'composer.json'))) {
        throw new Error(`No installed package at ${target}`)
    }

    for (const name of readdirSync(target)) {
        rmSync(join(target, name), { recursive: true, force: true })
    }

    for (const entry of entries) {
        cpSync(join(source, entry), join(target, entry), { recursive: true })
    }
}

/** One line for each file that is missing, extra or different in `target`. */
export function compareTrees(source, target, entries) {
    const expected = entries.flatMap((entry) => (
        statSync(join(source, entry)).isDirectory() ? listFiles(join(source, entry)).map((file) => `${entry}/${file}`) : [entry]
    ))
    const unmatched = new Set(listFiles(target))
    const differences = []

    for (const file of expected) {
        if (!unmatched.delete(file)) {
            differences.push(`missing: ${file}`)
        } else if (!readFileSync(join(source, file)).equals(readFileSync(join(target, file)))) {
            differences.push(`different: ${file}`)
        }
    }

    return [...differences, ...[...unmatched].map((file) => `not in the ref: ${file}`)]
}

/**
 * Adds the package's own test autoloading to this application's composer.json data, which
 * otherwise carries it for the importer alone.
 */
export function addTestAutoload(host, packageJson, packageDir) {
    const own = packageJson['autoload-dev'] ?? {}
    const prefixed = (paths) => [paths].flat().map((path) => `${packageDir}/${path}`)
    const dev = (host['autoload-dev'] ??= {})
    dev['psr-4'] ??= {}

    for (const [namespace, paths] of Object.entries(own['psr-4'] ?? {})) {
        dev['psr-4'][namespace] = prefixed(paths)
    }

    if (own.files) {
        dev.files = [...(dev.files ?? []), ...prefixed(own.files)]
    }

    return host
}

/**
 * Gives the package's entry in Composer's installed.json data the ref's autoloading and `extra`.
 *
 * `composer dump-autoload` and the Laravel and Statamic package discovery read that entry, not the
 * package's own composer.json.
 */
export function applyPackageSettings(installed, name, packageJson) {
    const entry = installed.packages.find((candidate) => candidate.name === name)

    if (!entry) {
        throw new Error(`vendor/composer/installed.json does not list "${name}"`)
    }

    for (const key of ['autoload', 'extra']) {
        if (packageJson[key] === undefined) {
            delete entry[key]
        } else {
            entry[key] = packageJson[key]
        }
    }

    return installed
}

/** Replaces the package installed in the application at `root` with the ref, and returns what it copied. */
export function syncPackage(root, source, name) {
    const packageDir = `vendor/${name}`
    const entries = syncedEntries(source)
    replaceTrees(source, join(root, packageDir), entries)
    const differences = compareTrees(source, join(root, packageDir), entries)

    if (differences.length > 0) {
        throw new Error(`The vendored package does not match the ref:\n${differences.join('\n')}`)
    }

    const packageJson = readJson(join(source, 'composer.json'))
    const update = (path, change) => writeFileSync(join(root, path), `${JSON.stringify(change(readJson(join(root, path))), null, 4)}\n`)
    update('vendor/composer/installed.json', (installed) => applyPackageSettings(installed, name, packageJson))
    update('composer.json', (host) => addTestAutoload(host, packageJson, packageDir))

    // Written from the installed release when Composer ran, and rebuilt when the application next starts
    for (const manifest of ['packages', 'services', 'addons']) {
        rmSync(join(root, 'bootstrap', 'cache', `${manifest}.php`), { force: true })
    }

    return entries
}

/**
 * Runs each file and returns the ones that failed.
 *
 * `php` runs one PHP command and returns its exit status. `report` receives the Markdown summary
 * as it grows, so a run stopped at its time limit still shows the files it finished.
 */
export function runFiles({ files, packageDir, php, report, now = Date.now }) {
    if (files.length === 0) {
        throw new Error('This shard has no files to run')
    }

    const failed = []
    report('| File | Result | Seconds |\n| --- | --- | --- |\n')

    for (const file of files) {
        const started = now()
        let result = 'passed'

        if (php(['artisan', 'test:seed-stache'], { APP_ENV: 'testing', DB_DATABASE: ':memory:' }) !== 0) {
            result = 'failed (Stache seed)'
        } else if (php(['artisan', 'test', `${packageDir}/${FEATURE_DIR}/${file}`, '--compact'], {}) !== 0) {
            result = 'failed'
        }

        if (result !== 'passed') {
            failed.push(file)
        }

        const seconds = Math.round((now() - started) / 1000)
        console.log(`${file}: ${result} in ${seconds}s`)
        report(`| \`${file}\` | ${result} | ${seconds} |\n`)
    }

    return failed
}

const appendTo = (variable, text) => {
    if (process.env[variable]) {
        appendFileSync(process.env[variable], text)
    }
}

function main([command, ...args]) {
    const root = join(dirname(fileURLToPath(import.meta.url)), '..')
    const name = process.env.PACKAGE ?? ''
    const repository = packageRepository(readJson(join(root, 'composer.lock')), name)
    const packageDir = `vendor/${name}`
    const source = args.find((arg) => arg.startsWith('--source='))?.slice('--source='.length)

    if (['split', 'sync'].includes(command) && !source) {
        throw new Error(`${command} needs --source=<package checkout>`)
    }

    if (command === 'repository') {
        console.log(`${name} is installed from ${repository}.`)
        appendTo('GITHUB_OUTPUT', `repository=${repository}\n`)
    } else if (command === 'split') {
        const files = featureFiles(source, name)
        const shards = splitFiles(files, readJson(join(root, TIMINGS_FILE))[name])
        console.log(`${files.length} files in ${shards.length} shards:\n${JSON.stringify(shards, null, 2)}`)
        appendTo('GITHUB_OUTPUT', `shards=${JSON.stringify(shards)}\n`)
    } else if (command === 'sync') {
        console.log(`The vendored package matches the ref in ${syncPackage(root, source, name).join(', ')}.`)
    } else if (command === 'run') {
        const failed = runFiles({
            files: JSON.parse(process.env.FILES),
            packageDir,
            php: (argv, env) => spawnSync('php', argv, { cwd: root, env: { ...process.env, ...env }, stdio: 'inherit' }).status,
            report: (markdown) => appendTo('GITHUB_STEP_SUMMARY', markdown),
        })

        if (failed.length > 0) {
            throw new Error(`${failed.length} Feature file(s) failed: ${failed.join(', ')}`)
        }
    } else {
        throw new Error('Usage: package-host-tests.mjs repository | split | sync | run')
    }
}

if (isMainModule(import.meta.url)) {
    try {
        main(process.argv.slice(2))
    } catch (error) {
        console.error(`::error::${error.message}`)
        process.exitCode = 1
    }
}
