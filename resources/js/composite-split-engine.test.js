// @vitest-environment jsdom

import Alpine from '@alpinejs/csp';
import { beforeAll, describe, expect, it } from 'vitest';

import { registerCompositeSplitEngine } from './composite-split-engine.js';

/** The real engine against the real `@alpinejs/csp` build; Alpine starts once for the file. */
beforeAll(() => {
	window.Alpine = Alpine;
	Alpine.data('splitForm', () => ({ total: '', whole: '', part: '' }));
	Alpine.start();
});

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * Render one calculator splitting `total` into a whole part and a fraction of `multiplier`.
 *
 * @param {{ multiplier?: number, decimals?: number }} options
 * @returns {Promise<{ scope: Record<string, *>, part: HTMLInputElement }>}
 */
async function mount({ multiplier = 16, decimals = 0 } = {}) {
	document.body.innerHTML = `
		<div data-calculator-context x-data="splitForm">
			<input name="whole" x-model="whole" data-split-of="total" data-split-strategy="integer" data-split-decimals="0">
			<input name="part" x-model="part" data-split-of="total" data-split-strategy="fractional_times"
				data-split-multiplier="${multiplier}" data-split-decimals="${decimals}">
		</div>`;

	const container = document.querySelector('[data-calculator-context]');
	Alpine.initTree(container);
	registerCompositeSplitEngine();
	await tick();

	return { scope: Alpine.$data(container), part: container.querySelector('[name="part"]') };
}

describe('composite split engine', () => {
	it.each([
		['16 ounces', 5.97, 16, 0, '6', '0'],
		['7 days', 2.95, 7, 0, '3', '0'],
		['16.000 ounces', 5.99999, 16, 3, '6', '0.000'],
		['a negative value', -5.0001, 16, 0, '-5', '0'],
	])('carries %s into the whole part', async (_name, total, multiplier, decimals, whole, part) => {
		const { scope } = await mount({ multiplier, decimals });

		scope.total = total;
		await tick();

		expect([scope.whole, scope.part]).toEqual([whole, part]);
		expect(scope.total).toBe(total);
	});

	it.each([
		[5.96, 0, '5', '15'],
		[5.97, 3, '5', '15.520'],
	])('leaves %s as it is with %s decimals', async (total, decimals, whole, part) => {
		const { scope } = await mount({ decimals });

		scope.total = total;
		await tick();

		expect([scope.whole, scope.part]).toEqual([whole, part]);
	});

	it('does not carry around a part the user is typing in', async () => {
		const { scope, part } = await mount();

		part.focus();
		scope.part = '15.99';
		scope.whole = '5';
		scope.total = 5.999;
		await tick();

		expect([scope.whole, scope.part]).toEqual(['5', '15.99']);
	});
});
