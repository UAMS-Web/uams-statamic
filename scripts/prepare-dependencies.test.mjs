import { describe, expect, it, vi } from 'vitest'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { reportDrift } from './prepare-dependencies.mjs'

describe('reportDrift on a lock it cannot parse (#2611)', () => {
    it.each(['composer.lock', 'package-lock.json'])('fails and names %s', (lock) => {
        const tree = mkdtempSync(join(tmpdir(), 'drift-'))
        const error = vi.spyOn(console, 'error').mockImplementation(() => {})

        try {
            writeFileSync(join(tree, lock), '<<<<<<< HEAD\n{}\n')

            expect(reportDrift(tree)).toBe(1)
            expect(error.mock.calls.join(' ')).toContain(lock)
        } finally {
            error.mockRestore()
            rmSync(tree, { recursive: true, force: true })
        }
    })
})
