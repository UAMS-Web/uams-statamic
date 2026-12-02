import { describe, it, expect } from 'vitest'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parityRegions, touchedLines, touchesRegion, evaluate } from './check-ci-parity.mjs'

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
