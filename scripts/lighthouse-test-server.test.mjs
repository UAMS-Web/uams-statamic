// Coverage for the hosted Lighthouse check of the test server (#2141).
//
// No test reaches a server or starts a browser. What is pinned is what the public log depends on:
// the address never gets through, each way the homepage can fail has its own message, and the
// measuring script's exit status is kept.

import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest'
import { spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { DEFAULT_LIGHTHOUSE_VERSION } from './lighthouse-homepage.mjs'
import { PLACEHOLDER, homepageUrl, redact, runCheck, unreachableReason } from './lighthouse-test-server.mjs'

const HERE = dirname(fileURLToPath(import.meta.url))
const SCRIPT = join(HERE, 'lighthouse-test-server.mjs')
const HOST = 'enterprise.example'
const SECRETS = [`https://${HOST}/`, HOST, '2001:db8::1701']

describe('homepageUrl', () => {
    it('takes an https address', () => {
        expect(homepageUrl(' https://Enterprise.example\n')).toBe('https://enterprise.example/')
    })

    it.each([undefined, '', '  '])('names the secret when it is %j', (value) => {
        expect(() => homepageUrl(value)).toThrow('no TEST_SERVER_URL secret')
    })

    it.each(['enterprise.example', 'http://enterprise.example/', 'ssh://enterprise.example/', 'https://kirk@enterprise.example/', 'https://kirk:tiberius@enterprise.example/'])('refuses %s without repeating it', (value) => {
        let message = ''
        try {
            homepageUrl(value)
        } catch (error) {
            message = error.message
        }

        expect(message).toContain('must be an https address')
        expect(message).not.toContain('enterprise')
    })
})

describe('redact', () => {
    it.each([
        ['loading https://enterprise.example/?lh=1', `loading ${PLACEHOLDER}?lh=1`],
        ['loading https://enterprise.example/bridge', `loading ${PLACEHOLDER}bridge`],
        ['loading ENTERPRISE.example', `loading ${PLACEHOLDER}`],
        ['connect ETIMEDOUT 192.0.2.1:443', `connect ETIMEDOUT ${PLACEHOLDER}:443`],
        ['connect ETIMEDOUT 2001:db8::1701', `connect ETIMEDOUT ${PLACEHOLDER}`],
        ["names: DNS:reliant.example, DNS:www.reliant.example", `names: ${PLACEHOLDER}, ${PLACEHOLDER}`],
    ])('cleans "%s"', (line, expected) => {
        expect(redact(line, SECRETS)).toBe(expected)
    })

    it('keeps the scores and the Lighthouse version', () => {
        const line = 'Median of 5 of 5 runs: score 69, first response 4203 ms, LCP 5950 ms on 13.6.0'

        expect(redact(line, SECRETS)).toBe(line)
    })
})

describe('unreachableReason', () => {
    const answer = (status, body = '') => async () => ({ status, text: async () => body })
    const failure = (error) => async () => { throw error }

    it('is null when the site answers', async () => {
        expect(await unreachableReason('https://enterprise.example/', answer(200, '<title>UAMS</title>'))).toBeNull()
    })

    it.each([
        ['a redirect', answer(301), 'it redirects (HTTP 301)'],
        ['a refusal', answer(403), 'it answered HTTP 403, not 200'],
        ["a server's default site", answer(200, 'Welcome to nginx'), 'another site answered'],
        ['a name that does not resolve', failure({ cause: { code: 'ENOTFOUND' } }), 'does not resolve'],
        ['a certificate for another name', failure({ cause: { code: 'ERR_TLS_CERT_ALTNAME_INVALID' } }), 'the certificate is for another name'],
        ['a closed connection', failure({ cause: { code: 'UND_ERR_SOCKET' } }), 'the server closed the connection'],
        ['a connection that times out', failure({ cause: { code: 'UND_ERR_CONNECT_TIMEOUT' } }), 'did not answer in time'],
        ['a page that times out', failure(new DOMException('slow', 'TimeoutError')), 'did not answer in time'],
        ['an error it does not know', failure({ cause: { code: 'CERT_HAS_EXPIRED' } }), 'the request failed (CERT_HAS_EXPIRED)'],
    ])('explains %s', async (_, request, expected) => {
        expect(await unreachableReason('https://enterprise.example/', request)).toContain(expected)
    })

    it('repeats nothing from an error message', async () => {
        const error = Object.assign(new Error('fetch failed'), { cause: new Error('connect to enterprise.example 192.0.2.1') })

        expect(await unreachableReason('https://enterprise.example/', failure(error))).toBe('the request failed')
    })
})

describe('runCheck', () => {
    let scratch

    beforeAll(() => {
        scratch = mkdtempSync(join(tmpdir(), 'lighthouse-test-server-'))
    })

    afterAll(() => {
        vi.unstubAllEnvs()
        rmSync(scratch, { recursive: true, force: true })
    })

    it('passes on both streams without the address, writes the summary and keeps the exit status', async () => {
        const script = join(scratch, 'check.mjs')
        const summary = join(scratch, 'summary.md')
        writeFileSync(script, "console.log('Run 1: score 69')\nconsole.error(`ERROR ${process.argv[3]} 192.0.2.1`)\nprocess.exitCode = 3\n")
        vi.stubEnv('GITHUB_STEP_SUMMARY', summary)
        const log = vi.spyOn(console, 'log').mockImplementation(() => {})
        const status = await runCheck('https://enterprise.example/', SECRETS, script)
        const printed = log.mock.calls.flat()
        log.mockRestore()

        expect(status).toBe(3)
        expect(printed.sort()).toEqual([`ERROR ${PLACEHOLDER} ${PLACEHOLDER}`, 'Run 1: score 69'])
        expect(readFileSync(summary, 'utf8')).toContain('    Run 1: score 69')
        expect(readFileSync(summary, 'utf8')).not.toContain('enterprise')
    })
})

describe('the command line', () => {
    it('fails and names the secret when it is missing', () => {
        const result = spawnSync(process.execPath, [SCRIPT], { encoding: 'utf8', env: { ...process.env, TEST_SERVER_URL: '' } })

        expect(result.stdout).toBe('::error::Not measured: the repository has no TEST_SERVER_URL secret.\n')
        expect(result.status).toBe(1)
    })
})

describe('the workflow', () => {
    const workflow = readFileSync(resolve(HERE, '../.github/workflows/lighthouse-test-server.yml'), 'utf8').replaceAll('\r\n', '\n')

    it('starts by hand only and needs no approval', () => {
        expect(workflow).toContain('\non:\n  workflow_dispatch:\n\n')
        expect(workflow).not.toMatch(/^\s+environment:/m)
    })

    it('reads one secret, in the step that measures', () => {
        expect(workflow.match(/secrets\.\w+/g)).toEqual(['secrets.TEST_SERVER_URL'])
    })

    it('uploads nothing, because the reports hold the address', () => {
        expect(workflow).not.toContain('upload-artifact')
    })

    it('downloads the Lighthouse release the script runs', () => {
        expect(workflow).toContain(`npx --yes lighthouse@${DEFAULT_LIGHTHOUSE_VERSION} --version`)
    })
})
