// @vitest-environment jsdom

import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';

import Alpine from '@alpinejs/csp';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { loadCalculatorEngines, needsCalculatorEngines } from './calculator-engines-loader.js';

/** One input per engine, each enough on its own to need the engines. */
const ENGINE_ELEMENTS = [
	['a calculated field', '<input name="out" data-calculation-type="math">'],
	['a split input', '<input name="lb" data-split-of="weight">'],
	['a reset button', '<button type="button" data-calculator-reset="local">Reset</button>'],
	['a synced input', '<input name="weight" data-sync-handle="weight">'],
];

/**
 * Every module a file reaches through static imports and re-exports, package names included.
 * A dynamic `import()` is not followed.
 *
 * @param {string} file
 * @param {Set<string>} [seen]
 * @returns {Set<string>}
 */
function staticImports(file, seen = new Set()) {
	if (seen.has(file)) return seen;
	seen.add(file);

	const source = readFileSync(file, 'utf8')
		.replace(/\/\*[\s\S]*?\*\//g, '')
		.replace(/^\s*\/\/.*$/gm, '');

	for (const [, specifier] of source.matchAll(/^\s*(?:import|export)\s+(?:[\w*{][^'";]*?from\s*)?['"]([^'"]+)['"]/gm)) {
		if (!specifier.startsWith('.')) {
			seen.add(specifier);
			continue;
		}

		const target = path.resolve(path.dirname(file), specifier);
		expect(existsSync(target), `${specifier} in ${file}`).toBe(true);
		staticImports(target, seen);
	}

	return seen;
}

beforeAll(() => {
	window.Alpine = Alpine;
	Alpine.data('sum', () => ({ a: '2', b: '3', out: '' }));
	Alpine.start();
});

beforeEach(() => {
	document.body.innerHTML = '';
});

describe('needsCalculatorEngines', () => {
	it('is false on a page with a form and no calculated field', () => {
		document.body.innerHTML = '<form><input name="a"><template><input name="b"></template></form>';

		expect(needsCalculatorEngines(document)).toBe(false);
	});

	it.each(ENGINE_ELEMENTS)('is true for %s', (_, html) => {
		document.body.innerHTML = `<form>${html}</form>`;

		expect(needsCalculatorEngines(document)).toBe(true);
	});

	it('finds a field that a condition keeps in a template inside a template', () => {
		document.body.innerHTML = `<form><template><div><template>${ENGINE_ELEMENTS[0][1]}</template></div></template></form>`;

		expect(needsCalculatorEngines(document)).toBe(true);
	});
});

describe('loadCalculatorEngines', () => {
	it('requests nothing on a page without a calculator', async () => {
		const load = vi.fn();

		expect(await loadCalculatorEngines(load)).toBe(false);
		expect(load).not.toHaveBeenCalled();
	});

	it('computes a field although Alpine started before the engines arrived', async () => {
		document.body.innerHTML = `
			<form x-data="sum">
				<input name="a" x-model="a">
				<input name="b" x-model="b">
				<input name="out" x-model="out" data-calculation-type="math"
					data-calculation-formula="[a] + [b]" data-calculation-decimals="0">
			</form>`;
		Alpine.initTree(document.body);

		expect(await loadCalculatorEngines()).toBe(true);

		await vi.waitFor(() => expect(document.querySelector('[name="out"]').value).toBe('5'));
	});

	it('reports a failed download and leaves the page working', async () => {
		document.body.innerHTML = ENGINE_ELEMENTS[0][1];
		const report = vi.spyOn(console, 'error').mockImplementation(() => {});
		const failure = new Error('offline');

		expect(await loadCalculatorEngines(() => Promise.reject(failure))).toBe(false);
		expect(report).toHaveBeenCalledWith(expect.stringContaining('[calculator-engines]'), failure);

		report.mockRestore();
	});
});

describe('the site bundle', () => {
	const js = (file) => path.resolve(import.meta.dirname, file);

	it('does not reach the formula library through a static import', () => {
		const reached = [...staticImports(js('site.js'))];

		// The walk follows the add-on's files and lists packages, or the next line proves nothing
		expect(reached).toContain('@alpinejs/csp');
		expect(reached.some((file) => file.endsWith('total-pricing-engine.js'))).toBe(true);

		expect(reached.filter((file) => file.startsWith('mathjs'))).toEqual([]);
	});

	it('keeps the formula library in the engines that load on demand', () => {
		expect([...staticImports(js('calculator-engines.js'))]).toContain('mathjs/number');
	});
});
