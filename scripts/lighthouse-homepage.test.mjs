// cspell:ignore doubleclick
// Coverage for the cache-bypassed homepage Lighthouse check (UAMS-Web/uams-statamic#2127).
//
// The runs themselves need a browser and a live server, so they are not exercised here.
// What is pinned is everything that decides whether a run is comparable with the #1738
// runs and whether it really bypasses the cache: the profile passed to Lighthouse, the
// unique URL per run, the median, and how a report is read.

import { describe, expect, it } from 'vitest'
import { spawnSync } from 'node:child_process'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import {
    BLOCKED_URL_PATTERNS,
    BYPASS_PARAM,
    DEFAULT_LIGHTHOUSE_VERSION,
    DEFAULT_RUNS,
    bypassUrl,
    describeProbe,
    lighthouseArgs,
    median,
    parseArgs,
    probeSucceeded,
    quoteForCmd,
    requestSucceeded,
    summarizeReport,
} from './lighthouse-homepage.mjs'

const SCRIPT = resolve(dirname(fileURLToPath(import.meta.url)), 'lighthouse-homepage.mjs')

describe('parseArgs', () => {
    it('defaults to five runs on Lighthouse 13.6.0', () => {
        const options = parseArgs(['--url', 'https://enterprise.example/'])

        expect(options).toEqual({ url: 'https://enterprise.example/', runs: 5, out: null, lighthouse: '13.6.0', chromePath: null })
        expect(DEFAULT_RUNS).toBe(5)
        expect(DEFAULT_LIGHTHOUSE_VERSION).toBe('13.6.0')
    })

    it('reads every option', () => {
        const options = parseArgs(['--url', 'http://kirk.test/', '--runs', '3', '--out', 'reports', '--lighthouse', '13.9.0', '--chrome-path', 'chrome'])

        expect(options).toEqual({ url: 'http://kirk.test/', runs: 3, out: 'reports', lighthouse: '13.9.0', chromePath: 'chrome' })
    })

    it.each([
        [[], '--url is required'],
        [['--url'], '--url needs a value'],
        [['--url', '--runs'], '--url needs a value'],
        [['--spock', 'x'], 'unknown option: --spock'],
        [['--url', 'ftp://uhura.example/'], '--url must be http or https'],
        [['--url', 'https://sulu.example/', '--runs', '0'], '--runs must be a whole number'],
        [['--url', 'https://sulu.example/', '--runs', '2.5'], '--runs must be a whole number'],
    ])('rejects %j', (argv, message) => {
        expect(() => parseArgs(argv)).toThrow(message)
    })
})

describe('bypassUrl', () => {
    it('adds the bypass parameter', () => {
        expect(bypassUrl('https://enterprise.example/', 'a1')).toBe(`https://enterprise.example/?${BYPASS_PARAM}=a1`)
    })

    it('keeps an existing query and replaces an earlier bypass value', () => {
        expect(bypassUrl('https://enterprise.example/?deck=7&lh=old', 'new')).toBe('https://enterprise.example/?deck=7&lh=new')
    })

    it('gives different tokens different URLs, which is what makes each run a cache miss', () => {
        expect(bypassUrl('https://enterprise.example/', '1')).not.toBe(bypassUrl('https://enterprise.example/', '2'))
    })
})

describe('median', () => {
    it.each([
        [[], null],
        [[69], 69],
        [[43, 76, 68, 76, 69], 69],
        [[4, 1, 3, 2], 2.5],
    ])('of %j is %s', (values, expected) => {
        expect(median(values)).toBe(expected)
    })

    it('leaves its input in place', () => {
        const values = [3, 1, 2]
        median(values)

        expect(values).toEqual([3, 1, 2])
    })
})

describe('lighthouseArgs', () => {
    const args = lighthouseArgs({ url: 'https://enterprise.example/?lh=1', outputPath: 'run-1.json', lighthouse: '13.6.0', chromePath: null })

    it('pins the Lighthouse version and writes JSON for the URL given', () => {
        expect(args.slice(0, 3)).toEqual(['--yes', 'lighthouse@13.6.0', 'https://enterprise.example/?lh=1'])
        expect(args).toContain('--output=json')
        expect(args).toContain('--output-path=run-1.json')
    })

    it('uses the #1738 Slow 4G mobile profile', () => {
        expect(args).toEqual(expect.arrayContaining([
            '--form-factor=mobile',
            '--screenEmulation.width=412',
            '--screenEmulation.height=823',
            '--screenEmulation.deviceScaleFactor=1.75',
            '--throttling-method=simulate',
            '--throttling.rttMs=150',
            '--throttling.throughputKbps=1638.4',
            '--throttling.cpuSlowdownMultiplier=4',
            '--max-wait-for-load=35000',
        ]))
    })

    it('blocks each of the seven ad and analytics patterns', () => {
        expect(BLOCKED_URL_PATTERNS).toHaveLength(7)
        for (const pattern of BLOCKED_URL_PATTERNS) {
            expect(args).toContain(`--blocked-url-patterns=${pattern}`)
        }
    })

    it('passes a Chrome path only when one is given', () => {
        expect(args.some((arg) => arg.startsWith('--chrome-path'))).toBe(false)
        expect(lighthouseArgs({ url: 'u', outputPath: 'o', lighthouse: '13.6.0', chromePath: 'C:/chrome.exe' })).toContain('--chrome-path=C:/chrome.exe')
    })
})

describe('quoteForCmd', () => {
    it.each([
        ['--throttling.rttMs=150', '--throttling.rttMs=150'],
        ['--blocked-url-patterns=*://*.doubleclick.net/*', '--blocked-url-patterns=*://*.doubleclick.net/*'],
        ['--chrome-path=C:/Program Files/Google/Chrome/Application/chrome.exe', '"--chrome-path=C:/Program Files/Google/Chrome/Application/chrome.exe"'],
        ['https://enterprise.example/?deck=7&lh=1', '"https://enterprise.example/?deck=7&lh=1"'],
        ['say "engage"', '"say ""engage"""'],
    ])('quotes %s as %s', (arg, expected) => {
        expect(quoteForCmd(arg)).toBe(expected)
    })
})

describe('summarizeReport', () => {
    it('reads the score as a whole number and the two timings', () => {
        const report = {
            categories: { performance: { score: 0.69 } },
            audits: { 'server-response-time': { numericValue: 4203 }, 'largest-contentful-paint': { numericValue: 5950.032 } },
        }

        expect(summarizeReport(report)).toEqual({ score: 69, firstResponseMs: 4203, largestContentfulPaintMs: 5950.032, error: null })
    })

    it('reports a runtime error and no score when Lighthouse could not load the page', () => {
        const report = { categories: { performance: { score: null } }, audits: {}, runtimeError: { message: 'NO_FCP' } }

        expect(summarizeReport(report)).toEqual({ score: null, firstResponseMs: null, largestContentfulPaintMs: null, error: 'NO_FCP' })
    })

    it('keeps a score of zero as zero', () => {
        expect(summarizeReport({ categories: { performance: { score: 0 } } }).score).toBe(0)
    })
})

describe('the cache probe', () => {
    const ok = (ms) => ({ status: 200, ms, error: null })
    const healthy = { plainFirst: ok(2500), plainRepeat: ok(560), unique: ok(2440) }

    it('names the three timings', () => {
        expect(describeProbe(healthy)).toBe('plain 2500 ms, plain repeat 560 ms, unique 2440 ms')
        expect(probeSucceeded(healthy)).toBe(true)
    })

    // Seen on the first live run: a pooled connection the server had closed failed in
    // 9 ms, and an earlier version printed "plain 9 ms", which reads as a cache hit.
    it('names a failed request as failed, never as a time', () => {
        const probe = { ...healthy, plainFirst: { status: null, ms: 9, error: 'SocketError: other side closed' } }

        expect(describeProbe(probe)).toBe('plain FAILED (SocketError: other side closed), plain repeat 560 ms, unique 2440 ms')
        expect(describeProbe(probe)).not.toContain('9 ms')
        expect(probeSucceeded(probe)).toBe(false)
    })

    it('treats a status other than 200 as a failed request', () => {
        const probe = { ...healthy, unique: { status: 503, ms: 40, error: null } }

        expect(requestSucceeded(probe.unique)).toBe(false)
        expect(describeProbe(probe)).toContain('unique FAILED (HTTP 503)')
        expect(probeSucceeded(probe)).toBe(false)
    })
})

describe('the command line', () => {
    it('exits 2 with a message on a usage error, before contacting anything', () => {
        const result = spawnSync(process.execPath, [SCRIPT], { encoding: 'utf8' })

        expect(result.status).toBe(2)
        expect(result.stderr).toContain('--url is required')
    })
})
