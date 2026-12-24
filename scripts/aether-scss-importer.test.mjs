import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { pathToFileURL } from 'node:url'
import { preprocessCSS, resolveConfig } from 'vite'
import {
    AETHER_GENERAL_URL,
    aetherScssImporter,
    declaredAddonScss,
    generalModuleContents,
} from './aether-scss-importer.mjs'

// Each test builds a throwaway host root holding `vendor/composer/installed.json` and the
// package directories it points at, so the importer reads exactly what Composer would leave.
let root

/**
 * Write a package into the fixture root and return its installed.json record.
 *
 * @param {string} name `vendor/package`
 * @param {object} extra the package's `extra`
 * @param {Record<string, string>} files paths relative to the package, with their contents
 */
function addPackage(name, extra, files = {}) {
    for (const [relative, contents] of Object.entries(files)) {
        const file = path.join(root, 'vendor', name, relative)
        fs.mkdirSync(path.dirname(file), { recursive: true })
        fs.writeFileSync(file, contents)
    }

    return { name, extra, 'install-path': `../${name}` }
}

function writeInstalled(packages) {
    fs.mkdirSync(path.join(root, 'vendor', 'composer'), { recursive: true })
    fs.writeFileSync(path.join(root, 'vendor', 'composer', 'installed.json'), JSON.stringify({ packages }))
}

// Compile through Vite's own SCSS pipeline, the one `npm run build` uses, rather than a bare
// `sass.compileString`: Vite supplies the file importer that resolves the `file:` URLs the
// generated module emits, and a bare Sass call has none.
async function compile(source) {
    const config = await resolveConfig({
        root,
        configFile: false,
        logLevel: 'silent',
        css: { preprocessorOptions: { scss: { importers: [aetherScssImporter(root)], silenceDeprecations: ['import'] } } },
    }, 'build')

    return (await preprocessCSS(source, path.join(root, 'entry.scss'), config)).code
}

beforeEach(() => {
    root = fs.mkdtempSync(path.join(os.tmpdir(), 'aether-scss-'))
})

afterEach(() => {
    fs.rmSync(root, { recursive: true, force: true })
})

describe('declaredAddonScss', () => {
    it('finds nothing when no add-on declares SCSS', () => {
        writeInstalled([
            addPackage('uams-web/aether-kirk', { statamic: { name: 'Kirk' } }),
            addPackage('laravel/framework', {}),
        ])

        expect(declaredAddonScss(root)).toEqual([])
    })

    it('lists add-ons in package-name order and each add-on\'s files in declared order', () => {
        writeInstalled([
            addPackage('uams-web/aether-spock', { statamic: {}, aether: { scss: ['b.scss', 'a.scss'] } }, { 'a.scss': '', 'b.scss': '' }),
            addPackage('uams-web/aether-kirk', { statamic: {}, aether: { scss: ['k.scss'] } }, { 'k.scss': '' }),
        ])

        expect(declaredAddonScss(root).map(({ name, file }) => [name, path.basename(file)])).toEqual([
            ['uams-web/aether-kirk', 'k.scss'],
            ['uams-web/aether-spock', 'b.scss'],
            ['uams-web/aether-spock', 'a.scss'],
        ])
    })

    it('ignores a package that declares SCSS but is not a Statamic add-on', () => {
        writeInstalled([
            addPackage('acme/not-an-addon', { aether: { scss: ['x.scss'] } }, { 'x.scss': '' }),
        ])

        expect(declaredAddonScss(root)).toEqual([])
    })

    it('does not load a file the add-on has but does not declare', () => {
        writeInstalled([
            addPackage('uams-web/aether-uhura', { statamic: {} }, { 'resources/scss/general/_index.scss': '.x{}' }),
        ])

        expect(declaredAddonScss(root)).toEqual([])
    })

    it('stops the build, naming the package, when a declared file is missing', () => {
        writeInstalled([addPackage('uams-web/aether-sulu', { statamic: {}, aether: { scss: ['gone.scss'] } })])

        expect(() => declaredAddonScss(root)).toThrow(/uams-web\/aether-sulu declares gone\.scss, but .* does not exist/)
    })

    it('refuses a declared path outside the package', () => {
        writeInstalled([
            addPackage('uams-web/aether-chekov', { statamic: {}, aether: { scss: ['../aether-scotty/x.scss'] } }),
            addPackage('uams-web/aether-scotty', { statamic: {} }, { 'x.scss': '' }),
        ])

        expect(() => declaredAddonScss(root)).toThrow(/uams-web\/aether-chekov declares \.\.\/aether-scotty\/x\.scss, which is outside the package/)
    })

    it.each([
        ['a string', 'x.scss'],
        ['an empty path', ['']],
        ['a non-string entry', [7]],
    ])('refuses extra.aether.scss given as %s', (_label, declared) => {
        writeInstalled([addPackage('uams-web/aether-mccoy', { statamic: {}, aether: { scss: declared } })])

        expect(() => declaredAddonScss(root)).toThrow(/uams-web\/aether-mccoy declares extra\.aether\.scss as .*; it must be a list of paths/)
    })

    it('says to run composer install when installed.json is missing', () => {
        expect(() => declaredAddonScss(root)).toThrow(/installed\.json not found\. Run `composer install`/)
    })
})

describe('generalModuleContents', () => {
    it('is empty for no files', () => {
        expect(generalModuleContents([])).toBe('')
    })

    it('imports each file by its file URL, in order', () => {
        const a = path.join(root, 'a.scss')
        const b = path.join(root, 'b.scss')

        expect(generalModuleContents([{ name: 'x', file: a }, { name: 'y', file: b }])).toBe(
            `@import "${pathToFileURL(a).href}";\n@import "${pathToFileURL(b).href}";`,
        )
    })
})

describe('aetherScssImporter through Sass', () => {
    it('compiles to the host rule alone when no add-on declares SCSS', async () => {
        writeInstalled([addPackage('uams-web/aether-kirk', { statamic: {} })])

        expect(await compile(`@import "${AETHER_GENERAL_URL}";\n.host { color: blue; }`)).toBe(await compile('.host { color: blue; }'))
    })

    it('emits declared add-on rules where the host imports them, and lets the host use their variables', async () => {
        writeInstalled([
            addPackage('uams-web/aether-spock', { statamic: {}, aether: { scss: ['_index.scss'] } }, { '_index.scss': '$spock-color: green;\n.spock { color: $spock-color; }\n' }),
            addPackage('uams-web/aether-kirk', { statamic: {}, aether: { scss: ['_index.scss'] } }, { '_index.scss': '.kirk { color: gold; }\n' }),
        ])

        const css = await compile(`.before { color: blue; }\n@import "${AETHER_GENERAL_URL}";\n.host { color: $spock-color; }`)

        expect(css.indexOf('.before')).toBeLessThan(css.indexOf('.kirk'))
        expect(css.indexOf('.kirk')).toBeLessThan(css.indexOf('.spock'))
        expect(css).toContain('.host {\n  color: green;\n}')
    })

    it('leaves other URLs to the next importer', () => {
        expect(aetherScssImporter(root).canonicalize('aether:other')).toBeNull()
        expect(aetherScssImporter(root).canonicalize('bootstrap/scss/functions')).toBeNull()
    })
})
