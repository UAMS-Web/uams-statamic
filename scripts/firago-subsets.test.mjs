import { describe, it, expect } from 'vitest'
import { existsSync, readFileSync, readdirSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

// #1737: each FiraGO weight and style is declared twice, the full file first and its
// `-latin` subset after it with a `unicode-range`. The browser checks the face declared
// last first, so the order is what makes a Latin page download only the subset while a
// character outside it still renders in FiraGO from the full file. This pins that order,
// that every declared file ships, and that the preloads name subsets the first render uses.

const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '..')
const fontDir = join(repoRoot, 'resources', 'fonts', 'firago')
const scss = readFileSync(join(repoRoot, 'resources', 'scss', 'bootstrap', 'uams_2020', 'uams-supporting', 'fonts.scss'), 'utf8')

/** Every `@font-face` block, in declaration order. */
const faces = [...scss.matchAll(/@font-face \{([\s\S]*?)\n\}/g)].map(([, body]) => ({
    key: `${body.match(/font-style: (\w+);/)[1]} ${body.match(/font-weight: (\d+);/)[1]}`,
    file: body.match(/firago\/([^"]+\.woff2)"/)[1],
    ranged: /unicode-range:/.test(body),
}))

describe('FiraGO subsets', () => {
    it('declares each full file before its Latin subset', () => {
        const fullFiles = readdirSync(fontDir).filter((f) => f.endsWith('.woff2') && !f.endsWith('-latin.woff2'))

        expect(fullFiles).toHaveLength(12)
        expect(faces).toHaveLength(24)
        for (let i = 0; i < faces.length; i += 2) {
            const [full, subset] = [faces[i], faces[i + 1]]
            expect(full.ranged, full.file).toBe(false)
            expect(subset.ranged, subset.file).toBe(true)
            expect(subset.key).toBe(full.key)
            expect(subset.file).toBe(full.file.replace('.woff2', '-latin.woff2'))
        }
        expect(faces.filter((face) => !face.ranged).map((face) => face.file).sort()).toEqual([...fullFiles].sort())
    })

    it('ships every file the stylesheet declares', () => {
        for (const { file } of faces) {
            expect(existsSync(join(fontDir, file)), file).toBe(true)
        }
    })

    it('preloads only Latin subsets the stylesheet declares', () => {
        for (const view of ['layout.antlers.html', join('pdf', 'news_release.antlers.html')]) {
            const preloads = [...readFileSync(join(repoRoot, 'resources', 'views', view), 'utf8').matchAll(/fonts\/firago\/([^"]+\.woff2)/g)].map((m) => m[1])

            expect(preloads.length, view).toBeGreaterThan(0)
            for (const file of preloads) {
                expect(file, view).toMatch(/-latin\.woff2$/)
                expect(faces.some((face) => face.file === file), file).toBe(true)
            }
        }
    })
})
