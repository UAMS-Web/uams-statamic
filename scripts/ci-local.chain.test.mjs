import { describe, it, expect } from 'vitest'
import { execFileSync, spawnSync } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { compare, controlFailures, parseWorkflow, readRepository } from '../.claude/skills/code-quality/scripts/check-aggregate-needs.mjs'
import { JOBS } from './ci-job.mjs'
import { driftLabel, worktreeDriftEntries } from './gate-pest.mjs'

// UAMS-Web/uams-statamic-archive#1735 and #296: `local-ci.json` is a HAND-maintained mirror of
// `.github/workflows/ci.yml` for the shared local CI runner, and the job SET is the part of it
// that silently rots: add a job to one file and the other keeps gating a branch by the old set,
// so a locally-green branch is gated differently than it would be on CI. The
// `.githooks/pre-commit` hook only catches staging one file without the other; it
// cannot see whether the two agree. These assert that they do.
// Since #373 the ORDER is deliberately not shared. ci.yml runs its jobs in
// parallel, because GitHub does not meter the standard runners they use for a
// public repository; the local runner keeps its cost-ordered chain because one
// machine runs the jobs serially whatever any graph says. So these cases pin the
// SET, and pin that the jobs declared here stay unchained apart from #387
// (`pest-report` reads the `pest` shards' output) and the aggregate `ci` job, which
// orders nothing (#337). The `checks` call's internal ordering is outside this
// scanner: its callee runs pint after composer-validate and synced-files, then
// rector and phpstan after pint (#580, #594). A pass here says
// nothing about independence inside that call.

const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '..')
const workflow = readFileSync(join(repoRoot, '.github', 'workflows', 'ci.yml'), 'utf8')
const mutationWorkflow = readFileSync(join(repoRoot, '.github', 'workflows', 'mutation.yml'), 'utf8')
const config = JSON.parse(readFileSync(join(repoRoot, 'local-ci.json'), 'utf8'))

// Jobs `local-ci.json` runs that have no ci.yml counterpart: the PHP resolution and install
// steps the shared runner leaves to the repository (setup-php and the install steps in ci.yml),
// and two checks of the sync's own output.
const LOCAL_ONLY = new Set(['php', 'dependencies', 'synced-files', 'handed-back-workflow'])

// The jobs `local-ci.json` runs in its chain order, less the local-only ones.
const CHAIN = config.jobs.map((job) => job.name).filter((name) => !LOCAL_ONLY.has(name))

// ci.yml job id -> the `local-ci.json` job name that mirrors it. Every job
// in the workflow must appear here or in REMOTE_ONLY below; an unmapped id fails the
// test, which is the point — a job added to CI has to be mirrored, not silently ignored.
const JOB_KEYS = {
    'test-isolation-guard': 'isolation',
    'class-file-guard': 'validate',
    'content-pointer-guard': 'content-pointer',
    'encoding-guard': 'encoding',
    spell: 'spell',
    js: 'js',
    build: 'build',
    mutate: 'mutate',
    // #387 splits the local pest job three ways in CI: the parallel band as a
    // four-shard matrix, the serial group beside it, and a job that merges the
    // shards' reports and runs the parallel band's checks on the merged report.
    pest: 'pest',
    'pest-serial': 'pest',
    'pest-report': 'pest',
    // #521 shards the browser job on Linux and merges the shards' reports in a
    // report job, as #387 does for the parallel band; locally it is one job.
    browser: 'browser',
    'browser-report': 'browser',
}

// ci.yml jobs with deliberately no local counterpart. Kept as an
// explicit list so a new job still has to be mirrored or named here: an unlisted one fails
// the stranger check below. `submodule-access` proves a GitHub-only secret on manual runs
// (UAMS-Web/uams-statamic-archive#2497). `checks` calls the shared chain (#580); see
// CALLED_CHAIN_KEYS below for the part of it the local runner mirrors. `ci` only reads
// the other jobs' results (#337). The first
// case in the parity block below pins that each
// still EXISTS in ci.yml, so a rename cannot leave a stale exemption behind.
const REMOTE_ONLY = new Set(['ci', 'submodule-access', 'checks'])

// ci.yml jobs that run on ubuntu-latest alone rather than on the three legs (#348):
// the browser suite and its report, Linux only since #521, and the guards that read
// only PHP tokens, class names and git objects, Linux only since #1171.
const LINUX_ONLY = ['browser', 'browser-report', 'class-file-guard', 'content-pointer-guard']

// ci.yml jobs that run on Linux and Windows but not macOS (#1171): each has a
// Windows-only path (CRLF, `\` paths, `.cmd` spawns) and macOS takes the Linux one.
// `mutate` is here too: its macOS run is the last step of `pest-serial`.
const LINUX_AND_WINDOWS = ['mutate', 'spell', 'encoding-guard', 'test-isolation-guard', 'build', 'js']

// The `checks` job calls the shared chain in UAMS-Web/uams-ci-workflows (#580), whose
// jobs this file cannot see. Of them, these are the ones the local runner mirrors, by
// the same `--jobs` key. The rest are why `checks` is in REMOTE_ONLY: synced-files is a
// local-only job by its own name, aggregate-needs has no local job (the comparison it
// makes runs in this file), and composer-validate runs a command the local `validate`
// job runs. Its mutation jobs have no local job: the local `encoding` job runs the annotation
// audit and the local `mutate` job is the tooling smoke (#639, #749). changed-tests is on for tests/Unit
// (#1237). A key dropped from the local chain while the call still runs its job
// fails the case that reads this list.
const CALLED_CHAIN_KEYS = ['no-emoji', 'pint', 'rector', 'phpstan', 'changed-tests']

// The `checks` line that mutates on a scheduled or manual run alone. A pull request's changed files are
// mutated by mutation.yml, so that `CI` does not wait for them (#2795).
const FULL_PASS_ONLY = "mutate: ${{ github.event_name == 'schedule' || github.event_name == 'workflow_dispatch' }}"

/**
 * Read the `jobs:` ids and their `needs:` edges out of ci.yml.
 *
 * Deliberately a small scanner rather than a YAML dependency: the workflow's job
 * headers and `needs:` lines sit at fixed indents, and the repo has no YAML
 * parser in devDependencies. Parsing starts at the top-level `jobs:` key because
 * `on:` also carries 2-space children (`pull_request:`, `push:`), which would
 * otherwise read as jobs. An unrecognized `needs:` form throws rather than being
 * skipped, so the test can never pass by failing to understand the file.
 */
function parseWorkflowJobs(yaml) {
    const lines = yaml.split(/\r?\n/)
    const start = lines.indexOf('jobs:')
    if (start === -1) {
        throw new Error('ci.yml has no top-level `jobs:` key.')
    }

    const jobs = new Map()
    let current = null

    for (const line of lines.slice(start + 1)) {
        // A non-indented, non-comment, non-blank line ends the `jobs:` block.
        if (/^\S/.test(line) && !line.startsWith('#')) {
            break
        }

        const header = line.match(/^ {2}([A-Za-z0-9_-]+):\s*$/)
        if (header) {
            current = header[1]
            jobs.set(current, { needs: null })
            continue
        }

        const needs = line.match(/^ {4}needs:(.*)$/)
        if (needs && current) {
            const value = needs[1].trim()
            // A bare `needs:` is the YAML block-sequence form, whose entries are on
            // the following lines. Throwing keeps the docblock's promise honest —
            // skipping it would leave the job looking like a second chain head.
            if (value === '') {
                throw new Error(`Block-sequence \`needs:\` on job ${current} is not supported by this scanner.`)
            }
            const list = value.startsWith('[')
                ? value.replace(/^\[|\]$/g, '').split(',').map((n) => n.trim()).filter(Boolean)
                : [value]
            if (list.length === 0 || list.some((n) => !/^[A-Za-z0-9_-]+$/.test(n))) {
                throw new Error(`Unparsed \`needs:\` form on job ${current}: ${value}`)
            }
            jobs.get(current).needs = list
        }
    }

    return jobs
}

describe('ci.yml <-> local-ci.json chain parity', () => {
    const allJobs = parseWorkflowJobs(workflow)
    const jobs = new Map([...allJobs].filter(([id]) => !REMOTE_ONLY.has(id)))

    it('keeps every remote-only job in ci.yml', () => {
        // Each listed job must exist, so a rename cannot leave a stale exemption
        // pointing at nothing while the renamed job slips past this guard unseen.
        for (const id of REMOTE_ONLY) {
            expect(allJobs.has(id)).toBe(true)
        }
    })

    it('finds every job the mirror knows about, and no stranger', () => {
        expect([...jobs.keys()].sort()).toEqual(Object.keys(JOB_KEYS).sort())
    })

    it('mirrors every ci.yml job with a job local-ci.json runs, and runs no unaccounted job', () => {
        // JOB_KEYS maps a ci.yml id to a local name; that name has to be a real job here,
        // or the mirror points at nothing and the ci.yml job goes unchecked locally.
        const mirrored = new Set([...Object.values(JOB_KEYS), ...CALLED_CHAIN_KEYS])
        expect([...mirrored].sort()).toEqual([...CHAIN].sort())
    })

    it('calls the shared chain at a release tag and mirrors its no-emoji, pint, rector, phpstan and changed-tests jobs locally (#580, #1237, #2070)', () => {
        // A branch would move under every run; a tag moves only when this file does.
        const checks = jobText(workflow, 'checks')
        expect(checks).toMatch(/^ {4}uses: UAMS-Web\/uams-ci-workflows\/\.github\/workflows\/ci\.yml@v\d+\.\d+\.\d+$/m)

        // Each mirrored job is still one the local runner chains, by the same name.
        for (const key of CALLED_CHAIN_KEYS) {
            expect(CHAIN, key).toContain(key)
        }
        // And none of them is also a job of this file, which would run it twice.
        for (const key of CALLED_CHAIN_KEYS) {
            expect(allJobs.has(key), key).toBe(false)
        }
    })

    it('turns on the shared coverage report for a full mutation pass (#1662)', () => {
        // A full pass runs the suite under coverage once and every shard loads the report (#1255).
        // Without the input, each shard runs the whole suite serially before it mutates anything.
        const checks = jobText(workflow, 'checks')
        const on = (text) => /^ {6}mutate-shared-coverage: true$/m.test(text)
        expect(on(checks)).toBe(true)

        // The chain declares the input from v0.19.0, but v0.19.0 is invalid YAML, so the pin is v0.19.1 or later.
        const [minor, patch] = checks.match(/ci\.yml@v0\.(\d+)\.(\d+)$/m).slice(1).map(Number)
        expect(minor > 19 || (minor === 19 && patch >= 1)).toBe(true)

        // Control: the same check fails on a call without the input.
        expect(on(checks.replace(/^ {6}mutate-shared-coverage: true\n/m, ''))).toBe(false)
    })

    it('lists in the `checks` comment the chain jobs that run for the inputs this caller passes (#749)', () => {
        // The chain runs mutate-ignore only when `mutate` or `mutate-ignore` is true, so a
        // comment naming it among the jobs that run describes a check nobody gets.
        const listed = (yaml) => {
            const comment = checksComment(yaml)
            const sentence = comment.match(/For this caller it runs (.+?), and reports/)
            expect(sentence, 'the `checks` comment names the jobs it runs').not.toBeNull()

            return sentence[1].split(/,\s*|\s+and\s+/).map((job) => job.trim()).filter(Boolean)
        }
        const runsMutateIgnore = (yaml) => {
            const checks = jobText(yaml, 'checks')

            // The comment lists what a pull request gets, and there `mutate` is off (#2795)
            return /^ {6}mutate: true$/m.test(checks) || /^ {6}mutate-ignore: true$/m.test(checks)
        }

        expect(listed(workflow)).toEqual(['composer-validate', 'synced-files', 'no-emoji', 'aggregate-needs', 'pint', 'rector', 'phpstan', 'changed-tests'])
        // changed-tests is listed because the call turns it on (#1237), and only then.
        expect(listed(workflow).includes('changed-tests')).toBe(/^ {6}changed-tests: true$/m.test(jobText(workflow, 'checks')))
        expect(listed(workflow).includes('mutate-ignore')).toBe(runsMutateIgnore(workflow))
        // And it names the job of this file that carries the same annotation audit.
        expect(checksComment(workflow)).toContain('the `encoding-guard` job above runs `scripts/check-mutate-ignore.php`')
        expect(jobText(workflow, 'encoding-guard')).toContain('php scripts/check-mutate-ignore.php app tests')
        expect(JOBS.encoding.map(([label]) => label)).toContain('mutate-ignore auditor')

        // Control: switching the input on makes the same comparison disagree.
        const planted = workflow.replace(/^( {6}mutate: ).+$/m, '$1true')
        expect(planted).not.toBe(workflow)
        expect(listed(planted).includes('mutate-ignore')).not.toBe(runsMutateIgnore(planted))
    })

    it('mutates all of `app` on a full pass alone, which cannot fail the chain on a score (#639, #2795)', () => {
        const checks = jobText(workflow, 'checks')
        const problems = (text) => [
            [FULL_PASS_ONLY, '`CI` waits for a mutation run on a pull request, or a full pass mutates nothing'],
            ['mutate-paths: app', 'the first-party code is not what is mutated'],
            ['mutate-advisory: true', 'a low score fails the required `CI` check'],
        ].filter(([line]) => ! text.split('\n').includes(`      ${line}`)).map(([, problem]) => problem)
        expect(problems(checks)).toEqual([])

        // Control: dropping the lines is reported, and so is the form that held `CI` back.
        expect(problems(checks.split('\n').filter((line) => ! /^ {6}mutate/.test(line)).join('\n'))).toHaveLength(3)
        expect(problems(checks.replace(FULL_PASS_ONLY, "mutate: ${{ github.event_name != 'push' }}"))).toHaveLength(1)
    })

    it('mutates the files a pull request changes in a workflow that `CI` does not need (#2795)', () => {
        // Read from the job on, so a comment that quotes a setting is not taken for the setting.
        const mutation = jobText(mutationWorkflow, 'mutation')
        const lines = (text) => text.split('\n').filter((line) => ! /^\s*#/.test(line))
        expect([...parseWorkflowJobs(mutationWorkflow).keys()]).toEqual(['mutation'])

        // It starts on a pull request and nothing else, and a newer push cancels the older run.
        expect(mutationWorkflow).toMatch(/^on:\n {2}pull_request:\n\n/m)
        expect(mutationWorkflow).toContain('concurrency:\n  group: ${{ github.workflow }}-${{ github.ref }}\n  cancel-in-progress: true\n')
        expect(lines(mutation)).toContain("    if: vars.RUN_REMOTE_CI != 'false'")

        // It calls the chain's mutation jobs alone, from the release that ci.yml calls.
        const pin = (text, file) => (text.match(new RegExp(`^ {4}uses: UAMS-Web/uams-ci-workflows/\\.github/workflows/${file}\\.yml@(v\\d+\\.\\d+\\.\\d+)$`, 'm')) ?? [])[1]
        const checks = jobText(workflow, 'checks')
        expect(pin(mutation, 'mutate')).toBeDefined()
        expect(pin(mutation, 'mutate')).toBe(pin(checks, 'ci'))

        // Without the first a pull request runs the whole suite first and times out (#1241), without the
        // second so does a changed class no test names (#2191), and the default limit is too short (#2269).
        expect(mutation).toMatch(/^ {6}mutate-changed-coverage-command: vendor\/bin\/pest .*--coverage-php="\$MUTATE_COVERAGE_OUT"$/m)
        expect(lines(mutation)).toContain('      mutate-changed-report-uncovered: true')
        expect(lines(mutation)).toContain('      mutate-timeout-minutes: 180')

        // Every other setting is one the full pass has too, with the same value.
        const own = /^ {6}mutate-(?:changed-coverage-command|changed-report-uncovered|timeout-minutes):/
        const differing = (text) => lines(text).filter((line) => /^ {6}mutate/.test(line) && ! own.test(line) && ! lines(checks).includes(line))
        const shared = lines(mutation).filter((line) => /^ {6}mutate/.test(line) && ! own.test(line)).map((line) => line.trim().split(':')[0])
        expect(shared).toEqual(['mutate-paths', 'mutate-advisory', 'mutate-shards', 'mutate-parallel', 'mutate-php-ini-values', 'mutate-submodules', 'mutate-submodules-token'])
        expect(differing(mutation)).toEqual([])

        // Control: a value changed in one of the two files alone is reported.
        expect(differing(mutation.replace('mutate-shards: 60', 'mutate-shards: 15'))).toEqual(['      mutate-shards: 15'])
    })

    it('keeps caller jobs independent except for reporting dependencies (#373, #387)', () => {
        // Check only the graph declared in this repository's ci.yml. The scanner
        // reads `checks` as one job, not the callee's jobs or their `needs:`.
        // The called chain deliberately orders its checks (#580); that accepted
        // narrowing of #373 is recorded in docs/DECISIONS.md (#594). Another edge
        // in this caller still needs its own recorded decision.
        //
        // The one allowed edge (#387) is not an ordering choice: `pest-report`
        // merges the `pest` shards' reports, so it cannot run before them.
        //
        // An empty result is evidence only if the scanner can still SEE an edge: a
        // parser that stopped matching `needs:` would report a clean fan-out for a
        // fully chained workflow, which is byte-identical to the truth. So the
        // control is a fixture carrying one edge, read by the same function, and it
        // has to come back with that edge AND with its head still null.
        const control = parseWorkflowJobs(
            ['jobs:', '  alpha:', '    runs-on: ubuntu-latest', '  beta:', '    needs: alpha', ''].join('\n'),
        )
        expect(control.get('beta').needs).toEqual(['alpha'])
        expect(control.get('alpha').needs).toBeNull()

        // `ci` needs every job and orders none of them: it runs last and reads their
        // results. The aggregate's own block below holds that list.
        const chained = [...allJobs].filter(([id, job]) => id !== 'ci' && job.needs !== null).map(([id, job]) => [id, job.needs])
        expect(chained).toEqual([['pest-report', ['pest']], ['browser-report', ['browser']]])
    })

    it('runs every job on a default run, chained, with no job that can skip itself (#296)', () => {
        // The private runner this replaces ran every job in this order and stopped at the
        // first failure; `chain` and `always` keep that. A `requires` entry would let a job
        // whose tool is missing report SKIPPED, which the shared runner counts as a pass.
        expect(config.chain).toBe(true)

        // The one exception is changed-tests (#1237), selected when a tests/Unit file
        // changes: with none it has nothing to compare. A skip for that reason is the
        // report's own answer, not a missing tool, and it still carries no `requires`.
        for (const job of config.jobs) {
            if (job.name === 'changed-tests') {
                expect(job.always, job.name).toBeUndefined()
                expect(job.paths, job.name).toEqual(['tests/Unit/**'])
            } else {
                expect(job.always, job.name).toBe(true)
            }
            expect(job.requires, job.name).toBeUndefined()
        }
    })

    it('runs php and dependencies first, build before browser, and `browser` last (#1727)', () => {
        // `php` is the job that makes the runner resolve and check PHP and hand it to every
        // job; `dependencies` installs the slot every later job reads. The `browser` regression
        // this pins: four CP smokes sat red on `main` for eleven days because tests/Browser
        // ran only when a human remembered to ask for it.
        expect(config.jobs.slice(0, 2).map((job) => job.name)).toEqual(['php', 'dependencies'])
        expect(config.jobs[0].run).toMatch(/^php\s/)
        expect(CHAIN.indexOf('build')).toBeLessThan(CHAIN.indexOf('browser'))
        expect(CHAIN.at(-1)).toBe('browser')
    })

    it('names a command that exists for every job', () => {
        // A job whose script was renamed fails only at dispatch, after every cheaper job has
        // run; this finds it without running anything.
        const pkg = JSON.parse(readFileSync(join(repoRoot, 'package.json'), 'utf8'))
        const composer = JSON.parse(readFileSync(join(repoRoot, 'composer.json'), 'utf8'))

        for (const { name, run } of config.jobs) {
            const [tool, first, second] = run.split(' ')

            if (tool === 'node') {
                expect(existsSync(join(repoRoot, first)), `${name}: ${first}`).toBe(true)
            } else if (tool === 'npm') {
                expect(pkg.scripts?.[second], `${name}: npm run ${second}`).toBeDefined()
            } else if (tool === 'composer') {
                expect(composer.scripts?.[first], `${name}: composer ${first}`).toBeDefined()
            } else {
                // php itself, or php running a vendor/bin tool the lock installs
                expect(tool, name).toBe('php')
                const bin = run.split(' ').find((word) => word.startsWith('vendor/bin/'))
                if (bin) {
                    expect(composer['require-dev']?.['pestphp/pest'], `${name}: ${bin}`).toBeDefined()
                }
            }
        }
    })

    it('names a job ci-job.mjs defines wherever a job runs it', () => {
        const named = config.jobs
            .map((job) => job.run.match(/^node scripts\/ci-job\.mjs (\S+)$/)?.[1])
            .filter(Boolean)
        expect(named.length).toBeGreaterThan(0)

        for (const job of named) {
            expect([...Object.keys(JOBS), 'content-pointer'], job).toContain(job)
        }
    })

    it('refuses a reused slot holding files the validated commit lacks, in the directories jobs read (#1889)', () => {
        // The shared runner's prepare.residue is the UAMS-Web/uams-statamic-archive#1889 guard
        // now: a file a commit deleted that a reused slot still holds is refused before any
        // job runs. #1889's files were under tests/, and larastan reads app/ and config/; an
        // emptied list would turn the guard off with every other case here still green.
        expect(config.prepare.residue).toEqual(expect.arrayContaining(['app', 'config', 'database', 'resources', 'routes', 'tests']))

        for (const dir of config.prepare.residue) {
            expect(existsSync(join(repoRoot, dir)), dir).toBe(true)
        }
    })

    it('fails on a stale composer.lock before the jobs that run PHP against it', () => {
        // Locally `dependencies` installs before `validate` by design (it is the job that
        // installs); what `validate` still saves is every costlier job after it.
        const order = config.jobs.map((job) => job.name)
        expect(order.indexOf('dependencies')).toBeGreaterThan(-1)
        expect(order.indexOf('validate')).toBeGreaterThan(order.indexOf('dependencies'))

        for (const job of ['encoding', 'pint', 'rector', 'mutate', 'phpstan', 'pest', 'browser']) {
            expect(order.indexOf(job), job).toBeGreaterThan(order.indexOf('validate'))
        }
    })

    it('runs the mutation smoke ci.yml runs, with its false-green guard', () => {
        // ci.yml fails a run that mutated nothing; `mutation.minScore` is the runner's
        // equivalent, and without it Pest's exit status alone passes an empty run.
        const mutate = config.jobs.find((job) => job.name === 'mutate')
        expect(mutate.mutation).toEqual({ minScore: 100 })
        // `pest-serial` holds the script, for its macOS leg, and `mutate` runs the same one by its alias
        const serial = jobText(workflow, 'pest-serial')
        const smoke = serial.slice(serial.indexOf('      - name: Run the mutation-tooling smoke (macOS)\n'))
        expect(smoke).toContain('        run: &mutation-smoke |\n')
        expect(smoke).toContain('vendor/bin/pest tests/Unit/Support/UamsAlert/AlertSiteKeyResolverTest.php')
        expect(smoke).not.toContain('--covered-only')
        expect(jobText(workflow, 'mutate')).toContain('      - name: Run the mutation-tooling smoke\n        run: *mutation-smoke\n')
        // It needs a coverage driver, and runs on macOS alone, after a failed band too
        const onMac = "        if: ${{ !cancelled() && runner.os == 'macOS' }}\n"
        expect(serial.split(onMac)).toHaveLength(3)
        expect(serial.slice(serial.indexOf(onMac))).toContain('          coverage: pcov\n')
        expect(mutate.run).toContain('vendor/bin/pest tests/Unit/Support/UamsAlert/AlertSiteKeyResolverTest.php --mutate --path=app/Support/UamsAlert')
        // The gate scripts' memory limit (#3212); the runner adds none of its own
        expect(mutate.run).toMatch(/^php -d memory_limit=4G vendor\/bin\/pest /)
        // Without --covered-only, so every line of the class is mutated (#1033)
        expect(mutate.run).toMatch(/--class="App\\Support\\UamsAlert\\AlertSiteKeyResolver"$/)
        expect(mutate.run).not.toContain('--covered-only')
        expect(jobText(workflow, 'mutate')).not.toContain('--covered-only')
    })

    it('sees a file the validated commit deleted still sitting in the worktree', () => {
        // worktreeDriftEntries is gate-pest.mjs's submodule drift probe; the superproject's
        // #1889 guard is prepare.residue (above). The UAMS-Web/uams-statamic-archive#1889 case exactly: UAMS-Web/uams-statamic-archive#1847 deleted these two audit tests, they were
        // absent from both validated commits, and the REUSING run executed and
        // passed them anyway. A surviving deletion is UNTRACKED — `??`, which
        // reads like an addition — so it is the status that must not be waved
        // through as harmless scratch.
        const entries = worktreeDriftEntries(
            '?? tests/Feature/FormidableNotificationAuditTest.php\0'
            + '?? tests/Feature/GravityFormsNotificationAuditTest.php\0',
        )

        expect(entries.map((e) => e.path)).toEqual([
            'tests/Feature/FormidableNotificationAuditTest.php',
            'tests/Feature/GravityFormsNotificationAuditTest.php',
        ])
        expect(driftLabel(entries[0].status)).toContain('surviving deletion')
    })

    it('survives the leading status column that a worktree-only change starts with', () => {
        // ` D path` — index unmodified, worktree changed — is what git writes for a
        // deleted-on-disk tracked file, and it is the FIRST record, so its leading
        // space is the first byte of the whole stream. Trimming that stream (as the
        // shared `capture()` helper does) shifts the field by one: the status reads
        // `D ` and the path loses its first character, so the refusal names a file
        // that does not exist. A short enough record vanishes under the `length < 4`
        // guard entirely, and the drifted run is allowed through — a false green in
        // the guard itself. The drift probe therefore reads RAW stdout.
        const raw = ' D app/Support/Gone.php\0?? scratch.txt\0'
        expect(worktreeDriftEntries(raw)[0]).toEqual({ status: ' D', path: 'app/Support/Gone.php', origin: null })

        // The shape the bug produced, pinned so a reintroduced trim is visible.
        expect(worktreeDriftEntries(raw.trim())[0].path).toBe('pp/Support/Gone.php')
        expect(worktreeDriftEntries(' M a\0'.trim())).toEqual([])
        expect(worktreeDriftEntries(' M a\0')).toHaveLength(1)
    })

    it('reads a clean worktree as no drift, and never invents an entry', () => {
        // The overwhelmingly common case. An empty status must parse to zero
        // entries — anything else turns every reused run into a false refusal.
        expect(worktreeDriftEntries('')).toEqual([])
        expect(worktreeDriftEntries('\0')).toEqual([])
    })

    it('parses the statuses a drifted worktree actually produces', () => {
        // A deleted app/ source file (larastan would otherwise analyze the stale
        // copy), a modified one, and a rename — whose ORIGIN path arrives as a
        // second NUL-terminated field and must be consumed, not read as a further
        // entry with two characters shorn off the front of its path.
        const entries = worktreeDriftEntries(
            ' D app/Support/Gone.php\0'
            + ' M app/Support/Edited.php\0'
            + 'R  app/Support/New.php\0app/Support/Old.php\0'
            + '?? scratch note.txt\0',
        )

        expect(entries).toHaveLength(4)
        expect(entries[2]).toEqual({ status: 'R ', path: 'app/Support/New.php', origin: 'app/Support/Old.php' })
        // The path with a space survives intact — the whole reason for `-z`, since
        // porcelain v1 would have delivered it quoted and C-escaped.
        expect(entries[3].path).toBe('scratch note.txt')
        expect(driftLabel(' D')).toContain('missing from the worktree')
        expect(driftLabel(' M')).toContain('content differs')
    })

    it('leaves composer validate and the no-emoji sweep to the called chain, and runs both locally (#2070)', () => {
        // The chain runs both for this caller, so a step here would run either a second time.
        const repeated = (yaml) => yaml.split(/\r?\n/).filter((line) => /^\s+(?:- )?run: .*(?:composer validate|check-no-emoji)/.test(line))
        expect(repeated(workflow)).toEqual([])

        // Control: the same search finds each step when it is put back.
        for (const step of ['composer validate --no-check-publish --no-check-all', 'node scripts/check-no-emoji.mjs']) {
            expect(repeated(`${workflow}\n      - run: ${step}\n`)).toEqual([`      - run: ${step}`])
        }

        // The flags scope the check to an application rather than a published package, as the chain's do.
        expect(JOBS.validate.map(([, command]) => command)).toContainEqual(['composer', 'validate', '--no-check-publish', '--no-check-all'])
        expect(config.jobs.find((job) => job.name === 'no-emoji').run).toBe('node .claude/skills/writing-comments/scripts/check-no-emoji.mjs')
    })

    it('runs the registered-patches check the chain runs in synced-files from v0.25.0 (#2076)', () => {
        const script = 'node .claude/skills/upstream-patch-lifecycle/scripts/check-registered-patches.mjs'
        const runs = (job) => job.run.split(/\s*&&\s*/).includes(script)
        const [minor] = jobText(workflow, 'checks').match(/ci\.yml@v0\.(\d+)\.\d+$/m).slice(1).map(Number)
        expect(minor).toBeGreaterThanOrEqual(25)
        expect(runs(config.jobs.find((job) => job.name === 'synced-files'))).toBe(true)

        // Control: the same search misses the job without the script.
        expect(runs({ run: 'node .claude/skills/synced-files/scripts/check-synced-files.mjs' })).toBe(false)
    })

    it('runs the PSR-4 class check with --dev in both places', () => {
        // Without `--dev`, a tree with no `vendor/` is treated as a non-dev install,
        // `autoload-dev` is skipped, and the check passes with `tests/` unread (#322).
        expect(workflow).toMatch(/composer dump-autoload --optimize --dev --strict-psr --dry-run --no-scripts/)
        expect(JOBS.validate.map(([, command]) => command)).toContainEqual(['composer', 'dump-autoload', '--optimize', '--dev', '--strict-psr', '--dry-run', '--no-scripts'])
    })

    it('runs the one-class-per-file check in both places', () => {
        // The PSR-4 check drops a second class silently, so this is the only step that
        // reports one (#555).
        expect(workflow).toMatch(/run: php scripts\/check-one-class-per-file\.php\n/)
        expect(JOBS.validate.map(([, command]) => command)).toContainEqual(['php', 'scripts/check-one-class-per-file.php'])
    })
})

/**
 * Read a file as it stands at a git ref, or say why the ref cannot be read.
 *
 * A ref that does not resolve is reported, not thrown, so a caller can skip with
 * a stated reason: a CI checkout has the commit under test and nothing else. A
 * ref that resolves but lacks the file throws, because that is a real finding
 * about the ref and must fail rather than skip.
 *
 * @param {string} cwd Any directory inside the repository to read.
 * @param {string} ref The ref to read the file at, such as `origin/main`.
 * @param {string} file The file's path relative to the repository root.
 * @returns {{source: string|null, unreachable: string|null}} The file's text, or
 *          the reason the ref could not be read.
 */
function readAtRef(cwd, ref, file) {
    // Check whether the ref names a commit in this checkout at all
    try {
        execFileSync('git', ['-C', cwd, 'rev-parse', '--verify', '--quiet', `${ref}^{commit}`], {
            stdio: ['ignore', 'pipe', 'pipe'],
        })
    } catch {
        return {
            source: null,
            unreachable: `${ref} does not resolve in this checkout, so ${file} cannot be read at it`,
        }
    }

    // Read the file at the ref; a missing file throws out of here on purpose
    return {
        source: execFileSync('git', ['-C', cwd, 'show', `${ref}:${file}`], {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        }),
        unreachable: null,
    }
}

describe('reading a file at a ref a checkout may not have (#375)', () => {
    // A throwaway repository with one commit and no remote: the shape of a CI
    // checkout, which has the commit under test and no `origin/main`.
    const withRepo = (body) => {
        const dir = mkdtempSync(join(tmpdir(), 'read-at-ref-'))
        try {
            const git = (...args) => execFileSync('git', ['-C', dir, ...args], { stdio: ['ignore', 'pipe', 'pipe'] })
            git('init', '--quiet')
            writeFileSync(join(dir, 'present.txt'), 'present\n')
            git('add', 'present.txt')
            git('-c', 'user.name=test', '-c', 'user.email=test@example.com', 'commit', '--quiet', '-m', 'one')
            body(dir)
        } finally {
            rmSync(dir, { recursive: true, force: true })
        }
    }

    it('reports a ref that does not resolve, naming it, instead of reading nothing', () => {
        withRepo((dir) => {
            expect(readAtRef(dir, 'origin/main', 'present.txt')).toEqual({
                source: null,
                unreachable: 'origin/main does not resolve in this checkout, so present.txt cannot be read at it',
            })
        })
    })

    it('reads the file when the ref resolves', () => {
        withRepo((dir) => {
            expect(readAtRef(dir, 'HEAD', 'present.txt')).toEqual({ source: 'present\n', unreachable: null })
        })
    })

    it('throws when the ref resolves but the file is not there, rather than skipping', () => {
        withRepo((dir) => {
            expect(() => readAtRef(dir, 'HEAD', 'absent.txt')).toThrow()
        })
    })
})

/**
 * The text of one job in ci.yml: its header line through the line before the next
 * job's header. Throws when the job is missing, so a rename cannot leave the cases
 * below reading an empty string.
 */
function jobText(yaml, id) {
    const lines = yaml.split(/\r?\n/)
    const start = lines.indexOf(`  ${id}:`)
    if (start === -1) {
        throw new Error(`ci.yml has no job ${id}.`)
    }
    const rest = lines.slice(start + 1)
    const end = rest.findIndex((line) => /^ {2}[A-Za-z0-9_-]+:\s*$/.test(line) || (/^\S/.test(line) && !line.startsWith('#')))

    return [lines[start], ...(end === -1 ? rest : rest.slice(0, end))].join('\n')
}

/**
 * The comment block directly above the `checks` job in ci.yml, with the `#` markers removed.
 *
 * @param  {string}  yaml
 * @return {string}
 */
function checksComment(yaml) {
    const lines = yaml.split(/\r?\n/)
    const start = lines.indexOf('  checks:')
    if (start === -1) {
        throw new Error('ci.yml has no job checks.')
    }
    let first = start
    while (first > 0 && /^ {2}#/.test(lines[first - 1])) {
        first--
    }

    return lines.slice(first, start).map((line) => line.replace(/^ {2}# ?/, '')).join(' ')
}

describe('the weekly scheduled mutation pass in ci.yml (#640)', () => {
    const ci = jobText(workflow, 'ci')
    const needed = ci.match(/^ {4}needs: \[([a-z, -]+)\]$/m)[1].split(', ')
    const jobIf = (id) => (jobText(workflow, id).match(/^ {4}if: (.+)$/m) ?? [])[1] ?? ''

    it('runs weekly on a schedule', () => {
        expect(workflow).toContain("  schedule:\n    - cron: '17 7 * * 1'\n")
    })

    it('starts only the `checks` call, with mutation on, and skips every other needed job', () => {
        expect(needed).toContain('checks')
        expect(needed.length).toBeGreaterThan(1)
        for (const id of needed.filter((job) => job !== 'checks')) {
            expect(jobIf(id), id).toContain("github.event_name != 'schedule'")
        }
        expect(jobIf('checks')).not.toContain('schedule')
        expect(jobText(workflow, 'checks')).toContain(`      ${FULL_PASS_ONLY}\n`)
        expect(jobText(workflow, 'checks')).not.toContain('php-checks:')
    })

    it('skips the aggregate on a scheduled run, where its needed jobs skip by design', () => {
        expect(jobIf('ci')).toBe("${{ !cancelled() && github.event_name != 'schedule' }}")
    })
})

describe('the aggregate `CI` job in ci.yml (#337)', () => {
    const ci = jobText(workflow, 'ci')

    it('leaves no job out of its `needs:`, read by the check the shared template ships', () => {
        expect(controlFailures()).toEqual([])

        const { workflows, allow, error } = readRepository(repoRoot)
        expect(error).toBeUndefined()
        expect(compare(workflows, allow)).toEqual([])
    })

    it('reports a job missing from its `needs:`, so the case above can fail', () => {
        const { workflows, allow } = readRepository(repoRoot)
        const planted = workflow.replace(/(\n {4}needs: \[[^\]]*), browser\]/, '$1]')
        expect(planted).not.toBe(workflow)

        const replaced = workflows.map((entry) => (entry.file === '.github/workflows/ci.yml' ? { file: entry.file, ...parseWorkflow(planted) } : entry))
        expect(compare(replaced, allow)).toEqual(['.github/workflows/ci.yml: job `browser` is not in the `needs:` list of the `CI` job, so nothing requires it'])
    })

    it('gives every job with steps a time limit (#2071)', () => {
        // Without `timeout-minutes` a hung job holds its runner for GitHub's default of 360 minutes.
        const unlimited = (yaml) => [...parseWorkflowJobs(yaml).keys()]
            .filter((id) => /^ {4}steps:$/m.test(jobText(yaml, id)))
            .filter((id) => !/^ {4}timeout-minutes: [1-9]\d*$/m.test(jobText(yaml, id)))
        expect(unlimited(workflow)).toEqual([])

        // Control: without any limit, the same search names every job but `checks`, which calls a workflow.
        const planted = workflow.replace(/^ {4}timeout-minutes: .*\r?\n/gm, '')
        expect(unlimited(planted)).toEqual([...parseWorkflowJobs(workflow).keys()].filter((id) => id !== 'checks'))
    })

    it('reads every other job on all three operating systems (#348)', () => {
        const legs = ['ubuntu-latest', 'windows-latest', 'macos-latest']
        // `checks` runs no job of its own here: its legs are the called chain's (#580).
        const onOneRunner = new Set(['ci', 'submodule-access', 'checks', ...LINUX_ONLY, ...LINUX_AND_WINDOWS])
        const ids = [...parseWorkflowJobs(workflow).keys()].filter((id) => !onOneRunner.has(id))
        expect(ids.length).toBeGreaterThan(0)

        // A job that only reads the legs' output keeps one leg per operating system
        // and runs each on Linux (#1148); the case for pest-report is pinned below.
        const readsLegsOnLinux = new Set(['pest-report'])
        for (const id of ids) {
            const job = jobText(workflow, id)
            expect(job, id).toContain(readsLegsOnLinux.has(id) ? '    runs-on: ubuntu-latest\n' : '    runs-on: ${{ matrix.os }}\n')
            expect(job, id).toContain(`        os: [${legs.join(', ')}]\n`)
            expect(job, id).toContain('      fail-fast: false\n')
            // No leg leaves the matrix: Windows shards the band too (#504).
            expect(job.includes('exclude:'), id).toBe(false)
            expect(job, id).not.toMatch(/^ +continue-on-error:/m)
        }
    })

    it('runs the browser suite, its report and the byte-reading guards on Linux only (#521, #1171)', () => {
        // Decided 2026-11-02: tests/Browser checks the same assets in Chromium on
        // every platform, so the Windows and macOS legs were dropped; #1171 dropped
        // them for the guards that read nothing an operating system changes. Each job
        // in LINUX_ONLY must still exist and must name no matrix leg.
        for (const id of LINUX_ONLY) {
            const job = jobText(workflow, id)
            expect(job, id).toContain('    runs-on: ubuntu-latest\n')
            expect(job, id).not.toContain('matrix.os')
        }
    })

    it('runs the jobs with a Windows-only path on Linux and Windows, without macOS (#1171)', () => {
        for (const id of LINUX_AND_WINDOWS) {
            const job = jobText(workflow, id)
            expect(job, id).toContain('    runs-on: ${{ matrix.os }}\n')
            expect(job, id).toContain('        os: [ubuntu-latest, windows-latest]\n')
            expect(job, id).toContain('      fail-fast: false\n')
            expect(job, id).not.toContain('macos-latest')
        }
    })

    it('runs whatever the needed jobs did, except in a cancelled run, and never carries the `RUN_REMOTE_CI` gate', () => {
        expect(ci).toContain('    name: CI\n')
        // `always()` would keep a replaced run open until this job had a runner (#2578)
        expect(ci).toContain("    if: ${{ !cancelled() && github.event_name != 'schedule' }}\n")
        expect(ci).not.toMatch(/^ {4}if: .*always\(\)/m)
        expect(ci).not.toContain('RUN_REMOTE_CI')
    })

    it('hands the step every needed job\'s result', () => {
        expect(ci).toContain("RESULTS: ${{ join(needs.*.result, ' ') }}\n")
    })

    const bashRuns = spawnSync('bash', ['-c', 'exit 0']).status === 0
    const resultsStep = ci.split('run: |\n')[1].replace(/^ {10}/gm, '').replace(/^\n+$/, '')
    const stepStatus = (results) => spawnSync('bash', ['-c', resultsStep], { env: { ...process.env, RESULTS: results } }).status

    it.skipIf(!bashRuns)('passes only when every needed job succeeded', () => {
        expect(stepStatus('success success success')).toBe(0)
        expect(stepStatus('success failure success')).toBe(1)
        expect(stepStatus('success skipped success')).toBe(1)
        expect(stepStatus('cancelled success')).toBe(1)
        expect(stepStatus('')).toBe(1)
    })
})

describe('the sharded pest job in ci.yml (#387)', () => {
    const pest = jobText(workflow, 'pest')
    const report = jobText(workflow, 'pest-report')

    // The shard numbers each leg runs: the `shard:` list on every leg, plus the
    // `include` entries that name a leg and a shard number of their own.
    const shardsPerLeg = (job) => {
        const list = job.match(/^ {8}shard: \[([0-9, ]+)\]$/m)
        const legs = job.match(/^ {8}os: \[([a-z, -]+)\]$/m)
        if (list === null || legs === null) {
            return null
        }
        const result = Object.fromEntries(legs[1].split(',').map((os) => [os.trim(), list[1].split(',').map((n) => Number(n.trim()))]))
        for (const [, os, shard] of job.matchAll(/^ {10}- os: ([a-z-]+)\n {12}shard: (\d+)$/gm)) {
            result[os].push(Number(shard))
        }
        return result
    }

    // The total each leg reads, from `SHARD_TOTAL: ${{ matrix.os == '<os>' && <n> || <m> }}`
    // or a plain number.
    const totalsPerLeg = (job, legs) => {
        const line = job.match(/^ {6}SHARD_TOTAL: (.+)$/m)
        if (line === null) {
            return null
        }
        const plain = line[1].match(/^(\d+)$/)
        const split = line[1].match(/^\$\{\{ matrix\.os == '([a-z-]+)' && (\d+) \|\| (\d+) \}\}$/)
        if (plain === null && split === null) {
            return null
        }
        return Object.fromEntries(legs.map((os) => [os, plain !== null ? Number(plain[1]) : Number(os === split[1] ? split[2] : split[3])]))
    }

    it('runs one shard per number from 1 to the total it and the merge both read, on every leg', () => {
        // The matrix, the total each shard passes to --shard and the total the
        // merge expects are three separate settings. A shard added to the matrix
        // without the totals runs a fraction of a band the merge never asks for; a
        // total raised without the matrix leaves part of the classes without a shard,
        // which the merge then refuses as missing inputs only if it is told the
        // new total.
        const shards = shardsPerLeg(pest)
        expect(shards, 'the pest job has no `shard:` or `os:` matrix line').not.toBeNull()
        const legs = Object.keys(shards)
        const pestTotals = totalsPerLeg(pest, legs)
        const reportTotals = totalsPerLeg(report, legs)
        expect(pestTotals, 'the pest job sets no SHARD_TOTAL this test can read').not.toBeNull()
        expect(reportTotals, 'pest-report sets no SHARD_TOTAL this test can read').not.toBeNull()

        for (const os of legs) {
            expect(shards[os].sort((a, b) => a - b), os).toEqual(Array.from({ length: pestTotals[os] }, (_, i) => i + 1))
            expect(reportTotals[os], os).toBe(pestTotals[os])
        }
        expect(pest).toContain("    name: Pest (parallel band, shard ${{ matrix.shard }} of ${{ matrix.os == 'windows-latest' && 6 || 4 }}, ${{ matrix.os }})\n")
        expect(report).toContain('--total="$SHARD_TOTAL"')
        // Two steps select the shard: the run elsewhere, and the listing on Windows (#504).
        expect(pest.split('--shard="$SHARD/$SHARD_TOTAL"')).toHaveLength(3)
    })

    it('gives the serial group the shards\' setup, step for step', () => {
        // pest-serial and the shards each build their own environment, and the
        // serial group is half of what the local pest job runs. A setup step
        // changed in one job and not the other gates the two halves of the band
        // differently, so everything from `steps:` through the route cache must be
        // byte-identical.
        const setup = (text, id) => {
            const from = text.indexOf('\n    steps:\n')
            const marker = '        run: APP_ENV=testing php artisan route:cache\n'
            const to = text.indexOf(marker)
            expect(from, `${id} has no steps:`).toBeGreaterThan(-1)
            expect(to, `${id} builds no route cache`).toBeGreaterThan(from)

            return text.slice(from, to + marker.length)
        }
        const serial = jobText(workflow, 'pest-serial')

        // A control: the comparison must see a one-character change.
        expect(setup(serial, 'pest-serial').replace('Set up PHP', 'Set up PHP!')).not.toBe(setup(pest, 'pest'))
        expect(setup(serial, 'pest-serial')).toBe(setup(pest, 'pest'))
    })

    it('runs each shard with the local parallel band command, plus --shard', () => {
        // Sharding changes which classes a runner gets, never how they run. So
        // once the shard selector and the per-shard report name are taken out,
        // the shard's flags must be the local runner's parallel-band flags, less
        // the memory passthru the local runner adds for a developer machine.
        // Two steps run the band: the shard, and the Windows shard from its file
        // list (#504). Each is held.
        const runLines = [...pest.matchAll(/^ {8}run: (php -d pcov\.enabled=0 vendor\/bin\/pest --parallel .*)$/gm)]
        expect(runLines, 'the pest job should run the shard and the Windows shard').toHaveLength(2)
        const remotes = runLines.map((line) => line[1]
            .replace(' --shard="$SHARD/$SHARD_TOTAL"', '')
            .replace(' --configuration="phpunit.shard-$SHARD.xml"', '')
            .replace('"junit-parallel-$SHARD.xml"', 'junit-parallel.xml')
            .split(' '))

        const script = readFileSync(join(repoRoot, 'scripts', 'gate-pest.mjs'), 'utf8')
        const localCall = script.match(/const parallelCode = runPhp\(\[(.*)\], tree\)/)
        expect(localCall, 'no parallel band call in scripts/gate-pest.mjs').not.toBeNull()
        const local = ['php', ...[...localCall[1].matchAll(/'([^']*)'|`[^`]*`|(parallelReport)/g)]
            .filter((m) => m[0].startsWith("'") || m[2])
            .map((m) => (m[2] ? 'junit-parallel.xml' : m[1]))]

        // A control: a drifted flag must make the two differ, or the comparison
        // proves nothing.
        expect([...remotes[0], '--stop-on-failure']).not.toEqual(local)
        expect(remotes[0]).toEqual(local)
        expect(remotes[1]).toEqual(local)
    })

    // What #516 changed about the Windows leg, as a list of what is missing, so
    // the old shape can be fed through the same check and shown to fail.
    const windowsShapeFailures = (pestJob, reportJob) => {
        const failures = []
        const shards = shardsPerLeg(pestJob)
        if (shards === null || shards['windows-latest']?.length !== 6) {
            failures.push('the Windows leg does not run six shards')
        }
        for (const os of ['ubuntu-latest', 'macos-latest']) {
            if (shards === null || shards[os]?.length !== 4) {
                failures.push(`${os} does not run four shards`)
            }
        }
        const totals = shards === null ? null : totalsPerLeg(pestJob, Object.keys(shards))
        if (totals === null || totals['windows-latest'] !== 6) {
            failures.push('the Windows shards do not read a total of six')
        }
        if (!pestJob.includes('          PREFIX: pest-shard-timings-${{ matrix.os }}-\n') || !pestJob.includes('actions/caches?key=$PREFIX&') || !pestJob.includes('--prefix="$PREFIX"')) {
            failures.push('the shards do not restore timings saved by their own operating system')
        }
        if (!reportJob.includes('          key: pest-shard-timings-${{ matrix.os }}-${{ github.run_id }}-${{ github.run_attempt }}\n')) {
            failures.push('pest-report does not save timings under its own operating system')
        }
        if (reportJob.includes("matrix.os == 'ubuntu-latest'")) {
            failures.push('pest-report saves timings from one operating system only')
        }
        return failures
    }

    it('runs the Windows leg in six shards balanced on Windows timings (#516)', () => {
        expect(windowsShapeFailures(pest, report)).toEqual([])

        // The committed fallback a Windows shard reads when the cache has no Windows entry.
        // It must be substantially populated. That is measured against the Linux fallback,
        // not a fixed count, so deleting test classes (which drops their timings from both
        // files) does not trip it.
        const fallback = JSON.parse(readFileSync(join(repoRoot, '.github', 'pest-shards.windows-latest.json'), 'utf8'))
        const linux = JSON.parse(readFileSync(join(repoRoot, '.github', 'pest-shards.json'), 'utf8'))
        expect(Object.keys(linux.timings).length).toBeGreaterThan(0)
        expect(Object.keys(fallback.timings).length).toBeGreaterThanOrEqual(Math.ceil(Object.keys(linux.timings).length * 0.9))
        expect(pest).toContain('            committed=".github/pest-shards.$MATRIX_OS.json"\n')
    })

    // What #1148 changed about pest-report, as a list of what is missing, so the
    // old shape can be fed through the same check and shown to fail.
    const linuxReportFailures = (pestJob, reportJob) => {
        const failures = []
        if (!reportJob.includes('\n    runs-on: ubuntu-latest\n')) {
            failures.push('pest-report does not run every leg on Linux')
        }
        if (!reportJob.includes('        os: [ubuntu-latest, windows-latest, macos-latest]\n')) {
            failures.push('pest-report does not keep one leg per shard operating system')
        }
        if (!reportJob.includes("      SHARD_PLATFORM: ${{ matrix.os == 'windows-latest' && 'Windows' || (matrix.os == 'macos-latest' && 'Darwin' || 'Linux') }}\n")
            || !reportJob.includes('--band=parallel --platform="$SHARD_PLATFORM"')) {
            failures.push('the skip baseline is not read for the shards\' platform')
        }
        if (!/key: pest-shard-timings-\$\{\{ matrix\.os \}\}-[^\n]+\n {10}enableCrossOsArchive: true\n/.test(reportJob)) {
            failures.push('pest-report saves timings a Windows runner cannot restore')
        }
        if (!/key: \$\{\{ steps\.choose-timings\.outputs\.key \}\}\n {10}enableCrossOsArchive: true\n/.test(pestJob)) {
            failures.push('the shards cannot restore timings saved on another operating system')
        }
        return failures
    }

    it('runs every band report leg on Linux, reading each leg as its shards\' platform (#1148)', () => {
        expect(linuxReportFailures(pest, report)).toEqual([])
        expect(report).toContain('    name: Pest (parallel band report)\n')
    })

    it('reports pest-report going back to a runner per operating system', () => {
        // The shape before #1148, rebuilt from this file, so the check above can fail.
        const oldReport = report
            .replace('\n    runs-on: ubuntu-latest\n', '\n    runs-on: ${{ matrix.os }}\n')
            .replace(/\n {6}SHARD_PLATFORM: .+/, '')
            .replace(' --platform="$SHARD_PLATFORM"', '')
            .replace('\n          enableCrossOsArchive: true\n', '\n')
        const oldPest = pest.replace('\n          enableCrossOsArchive: true\n', '\n')
        expect(oldReport).not.toBe(report)
        expect(oldPest).not.toBe(pest)

        expect(linuxReportFailures(oldPest, oldReport)).toEqual([
            'pest-report does not run every leg on Linux',
            'the skip baseline is not read for the shards\' platform',
            'pest-report saves timings a Windows runner cannot restore',
            'the shards cannot restore timings saved on another operating system',
        ])
    })

    it('reports the Windows leg going back to the old four-way split on Ubuntu timings', () => {
        // The shape before #516, rebuilt from this file, so the check above can fail.
        const oldPest = pest
            .replace(/\n {8}include:\n {10}- os: windows-latest\n {12}shard: 5\n {10}- os: windows-latest\n {12}shard: 6\n/, '\n')
            .replace(/SHARD_TOTAL: .+/, 'SHARD_TOTAL: 4')
            .replace('PREFIX: pest-shard-timings-${{ matrix.os }}-', 'PREFIX: pest-shard-timings-')
        const oldReport = report
            .replace('key: pest-shard-timings-${{ matrix.os }}-', 'key: pest-shard-timings-')
            .replace("if: github.event_name == 'push' && github.ref == 'refs/heads/main'\n", "if: github.event_name == 'push' && github.ref == 'refs/heads/main' && matrix.os == 'ubuntu-latest'\n")
        expect(oldPest).not.toBe(pest)
        expect(oldReport).not.toBe(report)

        expect(windowsShapeFailures(oldPest, oldReport)).toEqual([
            'the Windows leg does not run six shards',
            'the Windows shards do not read a total of six',
            'the shards do not restore timings saved by their own operating system',
            'pest-report does not save timings under its own operating system',
            'pest-report saves timings from one operating system only',
        ])
    })
})
