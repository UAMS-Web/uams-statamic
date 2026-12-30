import { describe, it, expect } from 'vitest'
import { execFileSync, spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parityRegions, touchedLines, touchesRegion, evaluate, localCiJobs, localOnlyRegions, namedJobs } from './check-ci-parity.mjs'

// UAMS-Web/uams-statamic-archive#2376: the CI-parity hook once fired on any staged runner change, so
// the legitimately one-sided changes all needed `--no-verify`, which also skips the
// unrelated merge-resolution gate in the same hook. These assert the hook gates on
// the marked REGIONS of ci.yml and the step scripts, and on any change to the files
// that are wholly the local mirror (#296).

const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '..')

// A hunk header for lines [start, start+count) of the new file. -U0, so context
// never widens the touched set.
const hunk = (start, count = 1) => `@@ -${start} +${start},${count} @@\n`

// A step script: line 3 to 5 is the marked region, the rest local-only.
const MJS = [
    'const x = 1',                                  // 1
    '',                                             // 2
    '// PARITY: mirrored by the pest job in ci.yml.', // 3
    "step('JOB pest')",                             // 4
    '// PARITY-END',                                // 5
    'function localOnly() { return 2 }',            // 6 <- unmarked
].join('\n')

const YML = [
    'jobs:',                                        // 1
    '  pest:',                                      // 2
    '    steps:',                                   // 3
    '      # PARITY: mirrored by the pest job in local-ci.json.', // 4
    '      - name: Run Pest',                       // 5
    '        run: vendor/bin/pest',                 // 6
    '      - name: Unmarked step',                  // 7
    '        run: echo hi',                         // 8
].join('\n')

describe('parityRegions', () => {
    it('scopes a step-script marker to its PARITY-END', () => {
        expect(parityRegions(MJS, 'mjs')).toEqual([{ start: 3, end: 5 }])
    })

    it('scopes a yml marker to the step it precedes, not to the rest of the file', () => {
        // 4 marker, 5 the step, 6 its `run:` — and it stops BEFORE line 7, the
        // next step, which is the boundary that makes this scoping rather than
        // "everything after the marker".
        expect(parityRegions(YML, 'yml')).toEqual([{ start: 4, end: 6 }])
    })

    it('gives a marker that delimits nothing no region at all', () => {
        // An un-delimited marker must not silently claim the rest of the file. An
        // earlier draft let ci.yml's two header notes run to EOF and reported 2289
        // covered lines in a 1062-line file — over-firing on every edit.
        const header = '// PARITY WITH REMOTE CI — describes the convention\nconst x = 1\n'
        expect(parityRegions(header, 'mjs')).toEqual([])
    })

    it('finds a marker sitting mid-comment-block, not only one directly above its step', () => {
        // In ci.yml a marker is often followed by further comment lines before
        // the step it annotates. Requiring the very next non-blank line to be the
        // step drops every such marker: an UNDER-fire, where a genuinely mirrored
        // step reads as unmarked. So the region has to reach past the rest of the
        // comment block to the step.
        const midBlock = [
            'jobs:', '  a:', '    steps:',
            '      # PARITY: mirrored by the a job.',
            '      # a second comment line before the step',
            '      - name: Run a',
            '        run: echo a',
        ].join('\n')
        expect(parityRegions(midBlock, 'yml')).toHaveLength(1)
    })

    it('sees regions in the REAL files, so a blind parser cannot pass the rest', () => {
        const mjs = readFileSync(join(repoRoot, 'scripts', 'gate-pest.mjs'), 'utf8')
        const yml = readFileSync(join(repoRoot, '.github', 'workflows', 'ci.yml'), 'utf8')
        expect(parityRegions(mjs, 'mjs').length).toBeGreaterThan(0)
        expect(parityRegions(yml, 'yml').length).toBeGreaterThan(20)
    })
})

describe('touchedLines', () => {
    it('attributes a pure deletion to the gap it sat in', () => {
        // A deletion has no new-file line of its own, so it would otherwise
        // register as touching nothing — removing a mirrored step would pass.
        // It is the gap between lines 4 and 5, inside a region only when both
        // of them are (UAMS-Web/uams-statamic-archive#2865).
        expect(touchedLines('@@ -5,3 +4,0 @@\n')).toEqual([4.5])
        expect(touchesRegion([4.5], [{ start: 3, end: 5 }])).toBe(true)
        expect(touchesRegion([4.5], [{ start: 1, end: 4 }])).toBe(false)
    })
})

describe('the gate decision', () => {
    const step = (diff, source = MJS, sourceOld = MJS) => ({ ciSource: YML, gateSteps: [{ diff, source, sourceOld }] })

    it('does NOT fire when a step-script change touches no marked region', () => {
        // The case UAMS-Web/uams-statamic-archive#2376 exists for: line 6 is `localOnly()`.
        expect(evaluate(step(hunk(6))).fire).toBe(false)
    })

    it('fires when only one side changes inside a marked region', () => {
        // Line 4 is inside the marked region.
        expect(evaluate(step(hunk(4))).fire).toBe(true)
    })

    it('does NOT fire when both sides change inside a marked region', () => {
        expect(evaluate({ ...step(hunk(4)), ciDiff: hunk(6) }).fire).toBe(false)
    })

    it('fires on a commit touching a marked AND an unmarked region together', () => {
        // The marked half still has no counterpart, so this must not be waved through.
        expect(evaluate(step(hunk(4) + hunk(6))).fire).toBe(true)
    })

    it('fires when a whole marked region is DELETED', () => {
        // The new-file side alone cannot see this: the staged source no longer
        // contains the region, so there is nothing left to intersect. Removing a
        // mirrored step outright is exactly the drift the gate exists to catch.
        const gone = ['const x = 1', '', 'function localOnly() { return 2 }'].join('\n')
        expect(evaluate(step('@@ -3,3 +2,0 @@\n', gone, MJS)).fire).toBe(true)
    })

    it('fires when a yml marked region changes with no local counterpart', () => {
        expect(evaluate({ ciSource: YML, ciDiff: hunk(6) }).fire).toBe(true)
    })

    it('counts any change to a wholly mirrored file, and pairs it with a ci.yml region change (#296)', () => {
        // local-ci.json and scripts/ci-job.mjs carry no markers: every line is the mirror.
        expect(evaluate({ ciSource: YML, mirrorDiffs: [hunk(1)] }).fire).toBe(true)
        expect(evaluate({ ciSource: YML, mirrorDiffs: [hunk(1)], ciDiff: hunk(6) }).fire).toBe(false)
        expect(evaluate({ ciSource: YML, mirrorDiffs: [''] }).fire).toBe(false)
    })
})

// A real `git diff -U0` between two texts, so the hunk headers are the ones the hook reads.
const diffOf = (before, after) => {
    const dir = mkdtempSync(join(tmpdir(), 'parity-'))
    try {
        writeFileSync(join(dir, 'a.yml'), before)
        writeFileSync(join(dir, 'b.yml'), after)
        try {
            execFileSync('git', ['diff', '--no-index', '--unified=0', 'a.yml', 'b.yml'], { cwd: dir, encoding: 'utf8' })
            return ''
        } catch (error) {
            // `git diff --no-index` exits 1 when the files differ.
            return error.stdout
        }
    } finally {
        rmSync(dir, { recursive: true, force: true })
    }
}

describe('the line after a marked yml step (#2865)', () => {
    // The same job as YML, as a file ends: a trailing newline after the last step.
    const LAST = [
        'jobs:',                                        // 1
        '  pest:',                                      // 2
        '    steps:',                                   // 3
        '      # PARITY: mirrored by the pest job in local-ci.json.', // 4
        '      - name: Run Pest',                       // 5
        '        run: vendor/bin/pest',                 // 6
        '',                                             // 7: the empty line after the final newline
    ].join('\n')

    const yml = (before, after) => evaluate({
        ciDiff: diffOf(before, after), ciSource: after, ciSourceOld: before,
    })

    it('ends a yml region on its step\'s last line, not on the blank line after it', () => {
        expect(parityRegions(LAST, 'yml')).toEqual([{ start: 4, end: 6 }])

        const separated = ['jobs:', '  pest:', '    steps:',
            '      # PARITY: mirrored', '      - name: A', '        run: a', '', '',
            '      - name: B', '        run: b'].join('\n')
        expect(parityRegions(separated, 'yml')).toEqual([{ start: 4, end: 6 }])
    })

    it('lets a job be added after the last marked step', () => {
        const after = LAST + '\n  extra:\n    steps:\n      - run: echo extra\n'
        expect(yml(LAST, after).fire).toBe(false)
    })

    it('lets a step be added right after a marked step', () => {
        const before = YML + '\n'
        const after = before.replace('        run: vendor/bin/pest\n', '        run: vendor/bin/pest\n\n      - name: New step\n        run: echo new\n')
        expect(after).not.toBe(before)
        expect(yml(before, after).fire).toBe(false)
    })

    it('still refuses an edit inside a marked step, or a line added to one', () => {
        // Each is a change to what the step runs, with no counterpart in the runner.
        expect(yml(LAST, LAST.replace('vendor/bin/pest', 'vendor/bin/pest --parallel')).fire).toBe(true)
        expect(yml(LAST, LAST.replace('        run: vendor/bin/pest\n', '        run: vendor/bin/pest\n        env:\n          X: 1\n')).fire).toBe(true)
        expect(yml(LAST, LAST.replace('      - name: Run Pest\n', '      - name: Run Pest\n        if: always()\n')).fire).toBe(true)
    })
})

describe('a marker in the middle of a comment block (#3238)', () => {
    // 4 the marker, 5 and 6 more comment, 7 the step it annotates, 8 its run:,
    // 9 the next step. The region has to reach the step, not stop at line 6.
    const MID = [
        'jobs:', '  pest:', '    steps:',
        '      # PARITY: mirrored by the pest job in local-ci.json.', // 4
        '      #',                                                            // 5
        '      # Why this step is shaped the way it is.',                     // 6
        '      - name: Run Pest',                                             // 7
        '        run: vendor/bin/pest',                                       // 8
        '      - name: Unmarked step',                                        // 9
        '        run: echo hi',                                               // 10
        '',
    ].join('\n')

    const yml = (before, after) => evaluate({
        ciDiff: diffOf(before, after), ciSource: after, ciSourceOld: before,
    })

    it('covers the annotated step and stops before the next one', () => {
        expect(parityRegions(MID, 'yml')).toEqual([{ start: 4, end: 8 }])
    })

    it('refuses an edit to the annotated step with no runner counterpart', () => {
        expect(yml(MID, MID.replace('run: vendor/bin/pest', 'run: vendor/bin/pest --parallel')).fire).toBe(true)
    })

    it('still lets the next, unmarked step change', () => {
        expect(yml(MID, MID.replace('run: echo hi', 'run: echo bye')).fire).toBe(false)
    })

    it('ends a region on its step, not in the comment above the next step', () => {
        // Before UAMS-Web/uams-statamic-archive#3238 a marker directly above its step also took in the next
        // step's leading comment, so editing that comment read as editing this step.
        const direct = [
            'jobs:', '  pest:', '    steps:',
            '      # PARITY: mirrored by the pest job in local-ci.json.', // 4
            '      - name: Run Pest',                                             // 5
            '        run: vendor/bin/pest',                                       // 6
            '',
            '      # Why the next step exists.',                                  // 8
            '      - name: Unmarked step',                                        // 9
            '        run: echo hi',                                               // 10
            '',
        ].join('\n')

        expect(parityRegions(direct, 'yml')).toEqual([{ start: 4, end: 6 }])
        expect(yml(direct, direct.replace('Why the next step exists.', 'Why it exists.')).fire).toBe(false)
    })

    it('covers the run: body of the real mutate step, not only the comment above it', () => {
        // Measured on UAMS-Web/uams-statamic-archive main at 32ad877cb: this marker's region was lines 675 to 689,
        // the comment block alone, and an edit to the step's run: body was refused.
        const real = readFileSync(join(repoRoot, '.github', 'workflows', 'ci.yml'), 'utf8')
        const lines = real.split('\n')
        const marker = lines.findIndex((l) => l.includes('# PARITY: mirrored by the mutate job in local-ci.json')) + 1
        const run = lines.findIndex((l) => l.includes('--mutate --path=app/Support/UamsAlert')) + 1

        expect(marker).toBeGreaterThan(0)
        expect(run).toBeGreaterThan(marker)

        const region = parityRegions(real, 'yml').find((r) => r.start === marker)
        expect(region).toBeDefined()
        expect(region.end).toBeGreaterThanOrEqual(run)
        expect(touchesRegion([run], [region])).toBe(true)
    })
})

describe('the suite PHP settings pair (#699)', () => {
    // ci.yml's two `ini-values:` lines and SUITE_PHP_INI in scripts/gate-pest.mjs set the
    // same `zend.assertions` and `pcre.jit` values, and #688 is what a disagreement costs.
    // Read from the REAL files, so moving either side out of its region turns these red
    // instead of leaving the check silently unable to fire.
    const ci = readFileSync(join(repoRoot, '.github', 'workflows', 'ci.yml'), 'utf8')
    const gatePest = readFileSync(join(repoRoot, 'scripts', 'gate-pest.mjs'), 'utf8')
    const lineOf = (source, test) => source.split('\n').map((l, i) => (test(l) ? i + 1 : 0)).filter(Boolean)
    const iniLines = lineOf(ci, (l) => /^\s*ini-values:.*zend\.assertions=1.*pcre\.jit=0/.test(l))
    const [declaration] = lineOf(gatePest, (l) => l.startsWith('export const SUITE_PHP_INI = '))
    const pair = (ciLine, scriptLine) => evaluate({
        ciDiff: ciLine ? hunk(ciLine) : '',
        ciSource: ci,
        ciSourceOld: ci,
        gateSteps: scriptLine ? [{ diff: hunk(scriptLine), source: gatePest, sourceOld: gatePest }] : [],
    })

    it('finds both ini-values lines and the declaration', () => {
        expect(iniLines).toHaveLength(2)
        expect(declaration).toBeGreaterThan(0)
    })

    it('fires on a change to the SUITE_PHP_INI values alone', () => {
        expect(pair(null, declaration)).toEqual({ fire: true, ciInRegion: false, scriptInRegion: true })
    })

    it('fires on a change to either ini-values line alone', () => {
        for (const line of iniLines) {
            expect(pair(line, null)).toEqual({ fire: true, ciInRegion: true, scriptInRegion: false })
        }
    })

    it('passes the same change made on both sides together', () => {
        for (const line of iniLines) {
            expect(pair(line, declaration)).toEqual({ fire: false, ciInRegion: true, scriptInRegion: true })
        }
    })
})

describe('the changed-tests region and the chain pin (#1682)', () => {
    // Moving the shared chain pin is a one-line change to the `uses:` line under
    // `checks:`, with nothing in local-ci.json to match. The region that marker
    // opens must hold the `changed-tests` inputs and not the pin, or every pin
    // move needs `--no-verify`, which skips the hook's other gates too. Read from
    // the REAL file, so moving the marker back above the pin turns this red.
    const ci = readFileSync(join(repoRoot, '.github', 'workflows', 'ci.yml'), 'utf8')
    const lines = ci.split('\n')
    const lineOf = (test) => lines.findIndex(test) + 1
    const marker = lineOf((l) => l.includes('# PARITY: mirrored by the changed-tests job in local-ci.json'))
    const pin = lineOf((l) => /^\s*uses: UAMS-Web\/uams-ci-workflows\/\.github\/workflows\/ci\.yml@v\d+\.\d+\.\d+\s*$/.test(l))
    const paths = lineOf((l) => /^\s*changed-tests-paths: /.test(l))
    const ciOnly = (line) => evaluate({ ciDiff: hunk(line), ciSource: ci, ciSourceOld: ci })

    it('finds the marker, the pin and the directory input', () => {
        expect(marker).toBeGreaterThan(0)
        expect(pin).toBeGreaterThan(0)
        expect(paths).toBeGreaterThan(marker)
    })

    it('passes a change to the pin alone', () => {
        expect(ciOnly(pin)).toEqual({ fire: false, ciInRegion: false, scriptInRegion: false })
    })

    it('still fires on a change to the changed-tests directory alone', () => {
        expect(ciOnly(paths)).toEqual({ fire: true, ciInRegion: true, scriptInRegion: false })
    })

    it('passes the directory change made with its local-ci.json counterpart', () => {
        expect(evaluate({ ciDiff: hunk(paths), ciSource: ci, ciSourceOld: ci, mirrorDiffs: [hunk(116)] }).fire).toBe(false)
    })
})

describe('local-only jobs in local-ci.json (#1689)', () => {
    // A job with no ci.yml counterpart has nothing to mirror, so a change to it
    // alone must commit without `--no-verify`. A job counts as local-only only
    // when its note says so AND no ci.yml marker names it AND it runs no
    // mirrored script; anything else in the file stays mirrored.
    const config = (jobs, php = '8.4') => `${JSON.stringify({ base: 'main', php, jobs }, null, 4)}\n`
    const JOBS = [
        { name: 'synced-files', _note: 'Local only. A hand edit fails the run.', run: 'node check-synced-files.mjs' },
        { name: 'dependencies', _note: 'Local only. Installs.', run: 'node scripts/prepare-dependencies.mjs' },
        { name: 'gate', _note: 'Local only. Says so, but runs a gate step.', run: 'node scripts/gate-pint.mjs' },
        { name: 'changed-tests', run: 'node changed-tests.mjs --tests tests/Unit' },
    ]
    const CI = '      # PARITY: mirrored by the local dependencies job\'s npm ci\n      # PARITY: mirrored by the changed-tests job in local-ci.json\n'
    const named = namedJobs([CI])
    const BEFORE = config(JOBS)
    const edit = (index, field, value) => config(JOBS.map((job, k) => (k === index ? { ...job, [field]: value } : job)))
    const localOnly = (before, after) => evaluate({ localCi: { diff: diffOf(before, after), source: after, sourceOld: before, named } })

    it('reads each job and the lines its object spans', () => {
        const jobs = localCiJobs(BEFORE)
        expect(jobs.map((job) => job.name)).toEqual(['synced-files', 'dependencies', 'gate', 'changed-tests'])
        const lines = BEFORE.split('\n')
        for (const job of jobs) {
            expect(lines[job.start - 1].trim()).toBe('{')
            expect(lines.slice(job.start - 1, job.end).join('\n')).toContain(`"name": "${job.name}"`)
            expect(lines[job.end - 1].trim()).toMatch(/^},?$/)
        }
    })

    it('names the jobs a marker names, and only on marker lines', () => {
        expect([...named].sort()).toEqual(['changed-tests', 'dependencies'])
        expect(namedJobs(['# mirrored by the synced-files job in local-ci.json\n']).size).toBe(0)
    })

    it('treats only the noted, unnamed job with no mirrored script as local-only', () => {
        const [synced] = localCiJobs(BEFORE)
        expect(localOnlyRegions(BEFORE, named)).toEqual([{ start: synced.start, end: synced.end }])
    })

    it('passes a change to a local-only job alone', () => {
        expect(localOnly(BEFORE, edit(0, 'run', 'node check-synced-files.mjs && node check-workflow-copies.mjs')).fire).toBe(false)
    })

    it('still fires on a one-sided change to a mirrored job (control)', () => {
        expect(localOnly(BEFORE, edit(3, 'run', 'node changed-tests.mjs --tests tests/Feature'))).toEqual({ fire: true, ciInRegion: false, scriptInRegion: true })
    })

    it('fires on a job whose note says local only when a marker names it, or it runs a mirrored script', () => {
        expect(localOnly(BEFORE, edit(1, 'run', 'node scripts/prepare-dependencies.mjs --x')).fire).toBe(true)
        expect(localOnly(BEFORE, edit(2, 'run', 'node scripts/gate-pint.mjs --x')).fire).toBe(true)
    })

    it('fires on a top-level setting, an added job, or a mirrored job relabelled local-only', () => {
        expect(localOnly(BEFORE, config(JOBS, '8.5')).fire).toBe(true)
        expect(localOnly(BEFORE, config([JOBS[0], { name: 'new', _note: 'Local only. New.', run: 'x' }, ...JOBS.slice(1)])).fire).toBe(true)
        // The old side still reads the job as mirrored, so the relabel cannot slip through.
        expect(localOnly(BEFORE, edit(3, '_note', 'Local only. Not any more.')).fire).toBe(true)
    })

    it('fires when the file cannot be read as jobs', () => {
        expect(localOnly(BEFORE, BEFORE.replace('"main"', 'main')).fire).toBe(true)
    })

    it('pairs a mirrored job change with its ci.yml counterpart', () => {
        const after = edit(3, 'run', 'node changed-tests.mjs --tests tests/Feature')
        const result = evaluate({ ciSource: YML, ciDiff: hunk(6), localCi: { diff: diffOf(BEFORE, after), source: after, sourceOld: BEFORE, named } })
        expect(result.fire).toBe(false)
    })

    it('reads the REAL files: php, synced-files and handed-back-workflow are the local-only jobs', () => {
        const real = readFileSync(join(repoRoot, 'local-ci.json'), 'utf8')
        const realNamed = namedJobs([readFileSync(join(repoRoot, '.github', 'workflows', 'ci.yml'), 'utf8')])
        const jobs = localCiJobs(real)
        const names = localOnlyRegions(real, realNamed).map((r) => jobs.find((job) => job.start === r.start).name)
        expect(names).toEqual(['php', 'synced-files', 'handed-back-workflow'])
        // The mirrored ones the header describes in prose stay mirrored.
        expect(names).not.toContain('phpstan')
        expect(names).not.toContain('dependencies')
    })

    it('decides a staged commit the same way through the hook\'s own entry point', () => {
        const root = mkdtempSync(join(tmpdir(), 'parity-local-'))
        try {
            const repo = join(root, 'repo')
            mkdirSync(join(repo, '.github', 'workflows'), { recursive: true })
            const inRepo = (...args) => execFileSync('git', ['-C', repo, ...args], { encoding: 'utf8' })
            inRepo('init', '-q')
            inRepo('config', 'user.email', 'gate@example.test')
            inRepo('config', 'user.name', 'Gate')
            writeFileSync(join(repo, '.github', 'workflows', 'ci.yml'), `jobs:\n  x:\n    steps:\n${CI}      - name: Step\n        run: echo\n`)
            writeFileSync(join(repo, 'local-ci.json'), BEFORE)
            inRepo('add', '.')
            inRepo('commit', '-q', '-m', 'seed')
            const check = () => spawnSync(process.execPath, [join(repoRoot, 'scripts', 'check-ci-parity.mjs')], { cwd: repo, encoding: 'utf8' }).status

            writeFileSync(join(repo, 'local-ci.json'), edit(0, 'run', 'node check-synced-files.mjs && node more.mjs'))
            inRepo('add', '.')
            expect(check()).toBe(0)

            writeFileSync(join(repo, 'local-ci.json'), edit(3, 'run', 'node changed-tests.mjs --tests tests/Feature'))
            inRepo('add', '.')
            expect(check()).toBe(2)
        } finally {
            rmSync(root, { recursive: true, force: true })
        }
    })
})

describe('the hook under a developer diff configuration (#2607)', () => {
    const script = join(repoRoot, 'scripts', 'check-ci-parity.mjs')
    const run = (config, stage) => {
        const dir = mkdtempSync(join(tmpdir(), 'parity-config-'))
        const git = (...args) => execFileSync('git', args, { cwd: dir, stdio: 'pipe' })
        try {
            mkdirSync(join(dir, '.github', 'workflows'), { recursive: true })
            mkdirSync(join(dir, 'scripts'))
            git('init', '-q')
            writeFileSync(join(dir, '.github', 'workflows', 'ci.yml'), YML)
            writeFileSync(join(dir, 'scripts', 'gate-pest.mjs'), MJS)
            git('add', '.')
            git('-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-qm', 'base', '--no-verify')
            stage(dir)
            git('add', '.')
            git('config', ...config)
            return spawnSync(process.execPath, [script], { cwd: dir, encoding: 'utf8' }).status
        } finally {
            rmSync(dir, { recursive: true, force: true })
        }
    }
    const editCi = (dir) => writeFileSync(join(dir, '.github', 'workflows', 'ci.yml'), YML.replace('vendor/bin/pest', 'vendor/bin/pest --ci'))
    const editBoth = (dir) => {
        editCi(dir)
        writeFileSync(join(dir, 'scripts', 'gate-pest.mjs'), MJS.replace("step('JOB pest')", "step('JOB pest --ci')"))
    }

    it.each([['color.diff', 'always'], ['diff.external', 'echo']])('still reads the diff with %s set', (...config) => {
        expect(run(config, editCi)).toBe(2)
        expect(run(config, editBoth)).toBe(0)
    })
})
