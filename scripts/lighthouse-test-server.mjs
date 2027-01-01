#!/usr/bin/env node
/**
 * Run the homepage Lighthouse check against the test server from a hosted runner (#2141).
 *
 * `.github/workflows/lighthouse-test-server.yml` calls this with the repository secret
 * `TEST_SERVER_URL`. It checks that the runner can load the homepage at that address, then
 * runs `lighthouse-homepage.mjs` and passes its lines on.
 *
 * THE OUTPUT IS PUBLIC, and the server's address must not be in it. GitHub hides the secret's own
 * value, but a network error can carry what the secret does not: the IP address it resolves to,
 * or another name from the server's certificate. So a failed check is reported in fixed words, and
 * every line passed on goes through `redact()` first. The reports hold the address too, so they
 * stay on the runner and are never uploaded.
 *
 * Usage:  TEST_SERVER_URL=<https address> node scripts/lighthouse-test-server.mjs
 * Exit:   the status of `lighthouse-homepage.mjs`, or 1 when the homepage cannot be loaded.
 */
import { spawn } from 'node:child_process'
import { lookup } from 'node:dns/promises'
import { appendFileSync } from 'node:fs'
import { isIP } from 'node:net'
import { dirname, join, resolve } from 'node:path'
import { createInterface } from 'node:readline'
import { fileURLToPath } from 'node:url'
import { isMainModule } from './gate-process.mjs'

const HERE = dirname(fileURLToPath(import.meta.url))

/** How long the homepage may take to answer: the first request after a deploy is slow. */
export const REACH_TIMEOUT_MS = 120_000

/** What stands in for the server's address in the output. */
export const PLACEHOLDER = '[test server]'

/** Why a request failed, by error code. No message here may name the server. */
const REASONS = {
    ENOTFOUND: 'TEST_SERVER_URL does not resolve to an address',
    EAI_AGAIN: 'TEST_SERVER_URL does not resolve to an address',
    ECONNREFUSED: 'the server refused the connection',
    ECONNRESET: 'the server closed the connection. TEST_SERVER_URL may not be the address the site answers on',
    UND_ERR_SOCKET: 'the server closed the connection. TEST_SERVER_URL may not be the address the site answers on',
    ERR_TLS_CERT_ALTNAME_INVALID: 'the certificate is for another name. TEST_SERVER_URL is not the address the site answers on',
    ETIMEDOUT: 'the server did not answer in time. It may not accept requests from GitHub',
    UND_ERR_CONNECT_TIMEOUT: 'the server did not answer in time. It may not accept requests from GitHub',
    TimeoutError: 'the server did not answer in time. It may not accept requests from GitHub',
}

/**
 * The homepage address, checked.
 *
 * @param  {string|undefined} value  The value of `TEST_SERVER_URL`.
 * @return {string}
 * @throws {Error} When it is missing or is not a plain https address. The message never repeats it.
 */
export function homepageUrl(value) {
    const text = (value ?? '').trim()
    if (text === '') {
        throw new Error('the repository has no TEST_SERVER_URL secret')
    }
    const url = URL.canParse(text) ? new URL(text) : null
    if (url === null || url.protocol !== 'https:' || url.username !== '' || url.password !== '') {
        throw new Error('TEST_SERVER_URL must be an https address, without a user name or password')
    }

    return url.toString()
}

/**
 * A line with every form of the server's address replaced.
 *
 * @param  {string}   line
 * @param  {string[]} secrets  The address, its host name and the IP addresses that name resolves to.
 * @return {string}
 */
export function redact(line, secrets) {
    // Longest first, so a value that is part of another does not leave the rest behind
    const values = secrets.filter((value) => value !== '').sort((a, b) => b.length - a.length)
    let clean = line
    for (const value of values) {
        clean = clean.replace(new RegExp(value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi'), PLACEHOLDER)
    }

    // Any other IPv4 address, and the names a certificate error lists
    return clean
        .replace(/\b\d{1,3}(?:\.\d{1,3}){3}\b/g, PLACEHOLDER)
        .replace(/\bDNS:[^\s,]+/g, PLACEHOLDER)
}

/**
 * Why the homepage cannot be measured, or null when it can.
 *
 * @param  {string} url
 * @param  {typeof fetch} [request]  Replaced in the tests.
 * @return {Promise<string|null>}  Fixed words, with nothing from the server but a status code.
 */
export async function unreachableReason(url, request = fetch) {
    let response
    let body
    try {
        response = await request(url, { redirect: 'manual', signal: AbortSignal.timeout(REACH_TIMEOUT_MS) })
        body = await response.text()
    } catch (error) {
        const code = error?.cause?.code ?? error?.code
        const key = typeof code === 'string' ? code : error?.name

        return REASONS[key] ?? `the request failed${/^[A-Z][A-Z0-9_]+$/.test(String(key)) ? ` (${key})` : ''}`
    }

    if (response.status >= 300 && response.status < 400) {
        return `it redirects (HTTP ${response.status}). TEST_SERVER_URL may not be the address the site answers on`
    }
    if (response.status !== 200) {
        return `it answered HTTP ${response.status}, not 200`
    }
    // A web server's default site answers 200 as well
    if (!/uams/i.test(body)) {
        return 'another site answered. TEST_SERVER_URL is not the address the site answers on'
    }

    return null
}

/**
 * Run the check and pass its output on, redacted, to the log and the run's summary.
 *
 * @param  {string}   url
 * @param  {string[]} secrets
 * @param  {string}   [script]  Replaced in the tests.
 * @return {Promise<number>}  The exit status.
 */
export async function runCheck(url, secrets, script = join(HERE, 'lighthouse-homepage.mjs')) {
    const child = spawn(process.execPath, [script, '--url', url], { stdio: ['ignore', 'pipe', 'pipe'] })
    const closed = new Promise((done) => {
        child.on('error', () => done(1))
        child.on('close', (status) => done(status ?? 1))
    })

    const lines = []
    const pass = async (stream) => {
        for await (const line of createInterface({ input: stream })) {
            const clean = redact(line, secrets)
            lines.push(clean)
            console.log(clean)
        }
    }
    await Promise.all([pass(child.stdout), pass(child.stderr)])
    const status = await closed

    if (process.env.GITHUB_STEP_SUMMARY) {
        appendFileSync(process.env.GITHUB_STEP_SUMMARY, `### Homepage Lighthouse check\n\n${lines.map((line) => `    ${line}`).join('\n')}\n`)
    }

    return status
}

/**
 * @return {Promise<number>}  The exit status.
 */
async function main() {
    let url
    try {
        url = homepageUrl(process.env.TEST_SERVER_URL)
    } catch (error) {
        console.log(`::error::Not measured: ${error.message}.`)

        return 1
    }

    const { hostname } = new URL(url)
    const addresses = isIP(hostname) !== 0 ? [] : await lookup(hostname, { all: true }).catch(() => [])
    const secrets = [url, hostname, ...addresses.map(({ address }) => address)]
    if (process.env.GITHUB_ACTIONS === 'true') {
        for (const value of secrets) {
            console.log(`::add-mask::${value}`)
        }
    }

    const reason = await unreachableReason(url)
    if (reason !== null) {
        console.log(`::error::This runner cannot load the test server's homepage: ${reason}.`)

        return 1
    }
    console.log("This runner can load the test server's homepage.")

    return runCheck(url, secrets)
}

if (isMainModule(import.meta.url)) {
    process.exitCode = await main()
}
