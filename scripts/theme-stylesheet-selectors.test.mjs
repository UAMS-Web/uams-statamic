// The main stylesheet's selector lists stay short (UAMS-Web/uams-statamic#2574).
//
// An `@extend` inside a nested selector that is itself extended makes Sass write every
// combination of the two. Two such lines on the "more" button wrote rules of up to 927
// selectors, 1 MB together, and nothing on the page looked different.

import path from 'node:path';

import * as sass from 'sass';
import { beforeAll, describe, expect, it } from 'vitest';

import { aetherScssImporter } from '../vendor/uams-web/aether-scss-importer/src/aether-scss-importer.mjs';

const root = path.resolve(import.meta.dirname, '..');

/** The longest list today is a 400-selector column rule; the "more" button's lists were longer. */
const MOST_SELECTORS_IN_A_RULE = 500;

/** Every rule of the compiled stylesheet: its selectors, without quotation marks, and its declarations. */
const rules = [];

beforeAll(() => {
	// The same importer and options as vite.config.js
	const { css } = sass.compile(path.join(root, 'resources/scss/bootstrap/uams_2020/app.scss'), {
		importers: [aetherScssImporter(root)],
		loadPaths: [path.join(root, 'node_modules')],
		quietDeps: true,
		silenceDeprecations: ['import'],
		logger: sass.Logger.silent,
	});

	for (const [, selectors, body] of css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
		rules.push({
			selectors: selectors.replaceAll('"', '').split(',').map((selector) => selector.trim()),
			declarations: Object.fromEntries(body.split(';')
				.filter((declaration) => declaration.includes(':'))
				.map((declaration) => declaration.trim().split(/:\s*(.*)/s, 2))),
		});
	}
});

/**
 * The declarations of the rules that name this selector exactly.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declarationsOf(selector) {
	return Object.assign({}, ...rules
		.filter((rule) => rule.selectors.includes(selector))
		.map((rule) => rule.declarations));
}

describe('the main stylesheet', () => {
	it('has no rule with a list of selectors as long as an @extend can make it', () => {
		// A stylesheet that did not compile to the real one would pass the next line
		expect(rules.length).toBeGreaterThan(5000);

		const tooLong = rules
			.filter((rule) => rule.selectors.length > MOST_SELECTORS_IN_A_RULE)
			.map((rule) => `${rule.selectors.length} selectors, starting with ${rule.selectors[0]}`);

		expect(tooLong).toEqual([]);
	});

	it.each([
		['light', '.uams-module.bg-gray', '.btn-outline-primary'],
		['dark', '.uams-module.bg-blue', '.btn-outline-white'],
	])('gives the "more" button on a %s background the outline button\'s look', (_, background, outline) => {
		const button = `${background} .more [class~=btn]:not([class*=btn-])`;

		for (const state of ['', ':hover', ':focus', ':disabled', ':not(:disabled):not(.disabled):active']) {
			const expected = declarationsOf(outline + state);

			expect(Object.keys(expected), outline + state).not.toEqual([]);
			expect(declarationsOf(button + state), button + state).toMatchObject(expected);
		}
	});
});
