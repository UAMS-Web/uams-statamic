#!/usr/bin/env node
// cspell:ignore doubleclick googleadservices pagead gstatic
/**
 * Run the homepage Lighthouse check with the page cache bypassed (UAMS-Web/uams-statamic#2127).
 *
 * Five mobile Lighthouse runs on the Slow 4G profile, each against a URL the page cache
 * has never seen, so every run is served by the application rather than by a cached copy.
 * Nothing on the server is changed: the bypass is a unique `lh` query string per run,
 * which the static cache keys on while `ignore_query_strings` is false.
 *
 * THE PROFILE MATCHES THE #1738 RUNS, so a result can be set beside them: Lighthouse
 * 13.6.0, a 412 x 823 screen at 1.75x, simulated throttling with a 150 ms round trip,
 * 1,638.4 kbps and a 4x CPU slowdown, a 35-second page load limit, and the same ad and
 * analytics requests blocked. Lighthouse runs through `npx` at a pinned version, so it
 * is not a dependency of this repository.
 *
 * THE CACHE PROBE is read from outside, before the runs and after them: two plain
 * requests to the base URL and one to a unique URL, each timed. A plain repeat that is
 * much faster than the unique request means the cache is serving the plain URL. The
 * probe changes nothing; it is how this script records that the cache was in the same
 * state on both sides of the runs without reading the server's configuration.
 *
 * The server address is an argument, never a file in this repository.
 *
 * Usage:  node scripts/lighthouse-homepage.mjs --url <base URL> [--runs 5] [--out <dir>]
 *                                               [--lighthouse 13.6.0] [--chrome-path <path>]
 * Exit:   0 = every run produced a score and both cache probes read, 1 = a run or a probe failed,
 *         2 = usage error.
 */
import { spawnSync } from 'node:child_process'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

/** The Lighthouse release the #1738 runs used. */
export const DEFAULT_LIGHTHOUSE_VERSION = '13.6.0'

/** How many runs make one check. */
export const DEFAULT_RUNS = 5

/** The per-run command limit the #1738 runs used, in milliseconds. */
export const RUN_TIMEOUT_MS = 75_000

/** Ad and analytics requests the #1738 runs blocked. */
export const BLOCKED_URL_PATTERNS = [
    '*://*.googletagmanager.com/*',
    '*://*.google-analytics.com/*',
    '*://*.doubleclick.net/*',
    '*://*.googleadservices.com/*',
    '*://*.google.com/ccm/*',
    '*://*.google.com/pagead/*',
    '*://*.gstatic.com/ads/*',
]

/** The query parameter that makes each URL unique to the cache. */
export const BYPASS_PARAM = 'lh'

/**
 * Parse the command line.
 *
 * @param  {string[]} argv  Arguments after the script name.
 * @return {{url: string, runs: number, out: string|null, lighthouse: string, chromePath: string|null}}
 * @throws {Error} When an option is unknown, a value is missing, or the URL is not http(s).
 */
export function parseArgs(argv) {
    const options = { url: '', runs: DEFAULT_RUNS, out: null, lighthouse: DEFAULT_LIGHTHOUSE_VERSION, chromePath: null }
    const names = { '--url': 'url', '--runs': 'runs', '--out': 'out', '--lighthouse': 'lighthouse', '--chrome-path': 'chromePath' }

    for (let i = 0; i < argv.length; i++) {
        const key = names[argv[i]]
        if (key === undefined) {
            throw new Error(`unknown option: ${argv[i]}`)
        }
        const value = argv[++i]
        if (value === undefined || value.startsWith('--')) {
            throw new Error(`${argv[i - 1]} needs a value`)
        }
        options[key] = value
    }

    if (options.url === '') {
        throw new Error('--url is required')
    }
    const parsed = new URL(options.url)
    if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
        throw new Error(`--url must be http or https, got ${parsed.protocol}`)
    }
    options.runs = Number(options.runs)
    if (!Number.isInteger(options.runs) || options.runs < 1) {
        throw new Error('--runs must be a whole number of at least 1')
    }

    return options
}

/**
 * The base URL with a bypass parameter added, keeping any query it already has.
 *
 * @param  {string} base   The URL to test.
 * @param  {string} token  A value no earlier request has used.
 * @return {string}
 */
export function bypassUrl(base, token) {
    const url = new URL(base)
    url.searchParams.set(BYPASS_PARAM, token)

    return url.toString()
}

/**
 * The median of a list of numbers; the mean of the middle two for an even count.
 *
 * @param  {number[]} values
 * @return {number|null}  Null for an empty list.
 */
export function median(values) {
    if (values.length === 0) {
        return null
    }
    const sorted = [...values].sort((a, b) => a - b)
    const middle = Math.floor(sorted.length / 2)

    return sorted.length % 2 === 1 ? sorted[middle] : (sorted[middle - 1] + sorted[middle]) / 2
}

/**
 * The Lighthouse command line for one run.
 *
 * @param  {{url: string, outputPath: string, lighthouse: string, chromePath: string|null}} run
 * @return {string[]}  Arguments for `npx`.
 */
export function lighthouseArgs({ url, outputPath, lighthouse, chromePath }) {
    const args = [
        '--yes',
        `lighthouse@${lighthouse}`,
        url,
        '--output=json',
        `--output-path=${outputPath}`,
        '--only-categories=performance',
        '--form-factor=mobile',
        '--screenEmulation.mobile',
        '--screenEmulation.width=412',
        '--screenEmulation.height=823',
        '--screenEmulation.deviceScaleFactor=1.75',
        '--throttling-method=simulate',
        '--throttling.rttMs=150',
        '--throttling.throughputKbps=1638.4',
        '--throttling.cpuSlowdownMultiplier=4',
        '--max-wait-for-load=35000',
        '--chrome-flags=--headless=new',
        '--quiet',
        ...BLOCKED_URL_PATTERNS.map((pattern) => `--blocked-url-patterns=${pattern}`),
    ]
    if (chromePath !== null) {
        args.push(`--chrome-path=${chromePath}`)
    }

    return args
}

/**
 * Quote one argument for `cmd.exe`, which runs `npx.cmd` on Windows.
 *
 * Node joins the arguments with spaces when it hands them to a shell, so an unquoted
 * path such as `C:/Program Files/...` arrives as two arguments and Lighthouse refuses
 * the command. An argument with a space, a double quote or a `cmd` metacharacter is
 * wrapped in double quotes, with any double quote inside it doubled.
 *
 * @param  {string} arg
 * @return {string}
 */
export function quoteForCmd(arg) {
    return /[\s"&|<>^()%!]/.test(arg) ? `"${arg.replaceAll('"', '""')}"` : arg
}

/**
 * The figures this check reports, read from one Lighthouse JSON result.
 *
 * @param  {object} report  A parsed Lighthouse result.
 * @return {{score: number|null, firstResponseMs: number|null, largestContentfulPaintMs: number|null, error: string|null}}
 */
export function summarizeReport(report) {
    const audit = (id) => report?.audits?.[id]?.numericValue ?? null
    const score = report?.categories?.performance?.score
    const error = report?.runtimeError?.message ?? null

    return {
        score: typeof score === 'number' ? Math.round(score * 100) : null,
        firstResponseMs: audit('server-response-time'),
        largestContentfulPaintMs: audit('largest-contentful-paint'),
        error,
    }
}

/**
 * Time one GET request.
 *
 * @param  {string} url
 * @return {Promise<{url: string, status: number|null, ms: number, error: string|null}>}
 */
async function timeRequest(url) {
    let failure = null
    // One retry on a network error: after the runs, the first probe can land on a pooled
    // connection the server closed while Lighthouse was running ("other side closed").
    for (let attempt = 1; attempt <= 2; attempt++) {
        const started = performance.now()
        try {
            const response = await fetch(url, { redirect: 'manual', headers: { 'user-agent': 'uams-statamic lighthouse-homepage cache probe' } })
            await response.arrayBuffer()

            return { url, status: response.status, ms: Math.round(performance.now() - started), error: null, attempts: attempt }
        } catch (error) {
            failure = { url, status: null, ms: Math.round(performance.now() - started), error: String(error?.cause ?? error), attempts: attempt }
        }
    }

    return failure
}

/**
 * Whether a probe request gave a usable timing: a 200 with no error.
 *
 * @param  {{status: number|null, error: string|null}} request
 * @return {boolean}
 */
export function requestSucceeded(request) {
    return request.error === null && request.status === 200
}

/**
 * Whether every request in a probe gave a usable timing.
 *
 * @param  {{plainFirst: object, plainRepeat: object, unique: object}} probe
 * @return {boolean}
 */
export function probeSucceeded({ plainFirst, plainRepeat, unique }) {
    return [plainFirst, plainRepeat, unique].every(requestSucceeded)
}

/**
 * Read the cache state from outside: two plain requests and one unique one.
 *
 * @param  {string} base
 * @param  {string} label  Distinguishes the before and after probes in the unique URL.
 * @return {Promise<{plainFirst: object, plainRepeat: object, unique: object}>}
 */
export async function probeCache(base, label) {
    const plainFirst = await timeRequest(base)
    const plainRepeat = await timeRequest(base)
    const unique = await timeRequest(bypassUrl(base, `probe-${label}-${Date.now()}`))

    return { plainFirst, plainRepeat, unique }
}

/**
 * Describe what a probe shows about the cache, in one line.
 *
 * A request that failed is named as failed, never shown as a time: a refused connection
 * returns in a few milliseconds and would otherwise read as a cache hit.
 *
 * @param  {{plainFirst: object, plainRepeat: object, unique: object}} probe
 * @return {string}
 */
export function describeProbe({ plainFirst, plainRepeat, unique }) {
    const show = (request) => requestSucceeded(request) ? `${request.ms} ms` : `FAILED (${request.error ?? `HTTP ${request.status}`})`

    return `plain ${show(plainFirst)}, plain repeat ${show(plainRepeat)}, unique ${show(unique)}`
}

/**
 * Run the check.
 *
 * @param  {ReturnType<typeof parseArgs>} options
 * @return {Promise<number>}  The exit status.
 */
async function main(options) {
    const out = resolve(options.out ?? join(tmpdir(), `lighthouse-homepage-${Date.now()}`))
    mkdirSync(out, { recursive: true })
    const npx = process.platform === 'win32' ? 'npx.cmd' : 'npx'

    const before = await probeCache(options.url, 'before')
    console.log(`Cache probe before: ${describeProbe(before)}`)

    const runs = []
    for (let i = 1; i <= options.runs; i++) {
        const url = bypassUrl(options.url, `${Date.now()}-${i}`)
        const outputPath = join(out, `run-${i}.json`)
        const args = lighthouseArgs({ url, outputPath, lighthouse: options.lighthouse, chromePath: options.chromePath })
        const result = spawnSync(npx, process.platform === 'win32' ? args.map(quoteForCmd) : args, {
            encoding: 'utf8',
            timeout: RUN_TIMEOUT_MS,
            shell: process.platform === 'win32',
        })

        let summary
        if (result.status !== 0) {
            const reason = result.error?.message ?? (result.stderr || '').trim().split('\n').filter((line) => line.trim() !== '').slice(-3).join(' | ')
            summary = { score: null, firstResponseMs: null, largestContentfulPaintMs: null, error: `lighthouse exited ${result.status ?? result.signal}: ${reason}` }
        } else {
            summary = summarizeReport(JSON.parse(readFileSync(outputPath, 'utf8')))
        }
        runs.push({ run: i, ...summary })
        console.log(`Run ${i}: score ${summary.score ?? '-'}, first response ${summary.firstResponseMs ?? '-'} ms, LCP ${summary.largestContentfulPaintMs === null ? '-' : Math.round(summary.largestContentfulPaintMs)} ms${summary.error ? `, ERROR ${summary.error}` : ''}`)
    }

    const after = await probeCache(options.url, 'after')
    console.log(`Cache probe after: ${describeProbe(after)}`)

    const scored = runs.filter((run) => run.score !== null && run.error === null)
    const result = {
        lighthouse: options.lighthouse,
        runs,
        median: {
            score: median(scored.map((run) => run.score)),
            firstResponseMs: median(scored.map((run) => run.firstResponseMs)),
            largestContentfulPaintMs: median(scored.map((run) => run.largestContentfulPaintMs)),
        },
        cacheProbe: { before, after },
    }
    // The summary keeps paths and timings only; the base URL is left out so the file can be shared.
    const shareable = JSON.parse(JSON.stringify(result, (key, value) => (key === 'url' ? undefined : value)))
    writeFileSync(join(out, 'summary.json'), `${JSON.stringify(shareable, null, 2)}\n`)

    console.log(`Median of ${scored.length} of ${runs.length} runs: score ${result.median.score ?? '-'}, first response ${result.median.firstResponseMs === null ? '-' : Math.round(result.median.firstResponseMs)} ms, LCP ${result.median.largestContentfulPaintMs === null ? '-' : Math.round(result.median.largestContentfulPaintMs)} ms`)
    console.log(`Reports: ${out}`)

    return scored.length === runs.length && probeSucceeded(before) && probeSucceeded(after) ? 0 : 1
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    let options
    try {
        options = parseArgs(process.argv.slice(2))
    } catch (error) {
        console.error(`lighthouse-homepage: ${error.message}`)
        process.exit(2)
    }
    process.exit(await main(options))
}
