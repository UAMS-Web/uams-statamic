/**
 * Sass importer that lets installed add-ons add general SCSS to the host build (#2353).
 *
 * The host writes one line, `@import "aether:general";`, and this importer answers it with
 * a generated module that imports every file an installed Statamic add-on declares in its
 * `composer.json`:
 *
 *     "extra": { "aether": { "scss": ["resources/scss/general/_index.scss"] } }
 *
 * Composer copies `extra` into `vendor/composer/installed.json`, which is what this reads,
 * so only installed packages count. A package is an add-on when it carries `extra.statamic`.
 * Add-ons load in package-name order; each add-on's files load in the order it lists them.
 *
 * This is for general SCSS only (shared variables, mixins, base rules). Block-specific
 * styles ship as each block's own stylesheet and are never declared here.
 *
 * The finding behind this design, and the options it was chosen over, are on #2351.
 */
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

/** The URL the host imports. */
export const AETHER_GENERAL_URL = 'aether:general';

/**
 * List the SCSS files the installed add-ons declare, in load order.
 *
 * @param {string} root The host's root directory (the one holding `vendor/`).
 * @returns {{ name: string, file: string }[]}
 */
export function declaredAddonScss(root) {
    const composerDir = path.join(root, 'vendor', 'composer');
    const installedPath = path.join(composerDir, 'installed.json');
    if (! fs.existsSync(installedPath)) {
        throw new Error(`aether-scss-importer: ${installedPath} not found. Run \`composer install\` before building the front end.`);
    }

    const installed = JSON.parse(fs.readFileSync(installedPath, 'utf8'));
    const packages = Array.isArray(installed) ? installed : installed.packages;
    if (! Array.isArray(packages)) {
        throw new Error(`aether-scss-importer: ${installedPath} has no package list.`);
    }

    const files = [];
    const addons = packages
        .filter((pkg) => pkg.extra?.statamic !== undefined && pkg.extra?.aether?.scss !== undefined)
        .sort((a, b) => (a.name < b.name ? -1 : a.name > b.name ? 1 : 0));

    for (const pkg of addons) {
        const declared = pkg.extra.aether.scss;
        if (! Array.isArray(declared) || declared.some((entry) => typeof entry !== 'string' || entry === '')) {
            throw new Error(`aether-scss-importer: ${pkg.name} declares extra.aether.scss as ${JSON.stringify(declared)}; it must be a list of paths relative to the package.`);
        }

        const packageDir = path.resolve(composerDir, pkg['install-path'] ?? path.join('..', pkg.name));
        for (const relative of declared) {
            const file = path.resolve(packageDir, relative);
            if (file !== packageDir && ! file.startsWith(packageDir + path.sep)) {
                throw new Error(`aether-scss-importer: ${pkg.name} declares ${relative}, which is outside the package.`);
            }
            if (! fs.existsSync(file)) {
                throw new Error(`aether-scss-importer: ${pkg.name} declares ${relative}, but ${file} does not exist.`);
            }
            files.push({ name: pkg.name, file });
        }
    }

    return files;
}

/**
 * The generated module's SCSS: one `@import` per declared file, or nothing.
 *
 * @param {{ name: string, file: string }[]} files
 * @returns {string}
 */
export function generalModuleContents(files) {
    return files.map(({ file }) => `@import ${JSON.stringify(pathToFileURL(file).href)};`).join('\n');
}

/**
 * The importer to register under `css.preprocessorOptions.scss.importers` in Vite.
 *
 * @param {string} root The host's root directory.
 */
export function aetherScssImporter(root) {
    return {
        canonicalize(url) {
            return url === AETHER_GENERAL_URL ? new URL(AETHER_GENERAL_URL) : null;
        },
        load(canonicalUrl) {
            if (canonicalUrl.href !== AETHER_GENERAL_URL) {
                return null;
            }

            return { contents: generalModuleContents(declaredAddonScss(root)), syntax: 'scss' };
        },
    };
}
