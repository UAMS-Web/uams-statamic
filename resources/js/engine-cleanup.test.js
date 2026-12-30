// @vitest-environment jsdom

import Alpine from '@alpinejs/csp';
import { beforeAll, describe, expect, it, vi } from 'vitest';

import { registerCalculatorSyncEngine } from './calculator-sync-engine.js';
import { registerCompositeSplitEngine } from './composite-split-engine.js';
import { registerPersonNameEngine } from './person-name-engine.js';

/** The options each engine registers with, so that a test can call `init` and its cleanup. */
const engines = vi.hoisted(() => []);

vi.mock('../../vendor/uams-web/aether-fieldtypes/resources/js/lib/alpine-engine.js', () => ({
	registerAlpineEngine: (options) => engines.push(options),
}));

beforeAll(() => {
	window.Alpine = Alpine;
	Alpine.data('cleanupForm', () => ({
		total: '',
		part: '',
		weight: '1',
		legal_name: {
			first_name: { text: '', phonetic_text: '' },
			no_middle_name: true,
			middle_name: { text: null, phonetic_text: null },
			no_nickname: true,
			nickname: { text: null, phonetic_text: null },
			last_name: { text: '', phonetic_text: '' },
			no_generational_suffix: true,
			generational_suffix: null,
			display_format: null,
		},
	}));
	Alpine.start();

	registerCompositeSplitEngine();
	registerCalculatorSyncEngine();
	registerPersonNameEngine();
});

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

/** Render a form holding `html` and give it its Alpine scope. */
function mount(html) {
	document.body.innerHTML = `<form x-data="cleanupForm">${html}</form>`;
	const form = document.querySelector('form');
	Alpine.initTree(form);

	return { form, scope: Alpine.$data(form) };
}

/** Run the registered `init` for `selector`, as the add-on does for each bound element. */
function bind(selector) {
	return engines.find((engine) => engine.selector === selector).init(document.querySelector(selector));
}

describe('an engine whose field is removed and added again', () => {
	it('leaves the new split input alone while it is typed in', async () => {
		const html = '<input name="part" data-split-of="total" data-split-strategy="fractional_times" data-split-multiplier="16">';
		const { form, scope } = mount(html);
		const cleanup = bind('[data-split-of]');

		form.innerHTML = '';
		cleanup?.();
		form.innerHTML = html;
		bind('[data-split-of]');

		form.querySelector('input').focus();
		scope.part = '15.99';
		scope.total = 5.5;
		await tick();

		expect(scope.part).toBe('15.99');
	});

	it('stops syncing the removed input and syncs the new one', async () => {
		const html = '<input name="weight" data-sync-handle="weight" data-calculation-type="math">';
		const { form, scope } = mount(html);
		const cleanup = bind('[data-sync-handle]');
		const store = () => Alpine.store('calcSync').values;

		form.innerHTML = '';
		cleanup?.();

		store().weight = '2';
		await tick();
		expect(scope.weight).toBe('1');

		scope.weight = '3';
		await tick();
		expect(store().weight).toBe('2');

		form.innerHTML = html;
		bind('[data-sync-handle]');
		store().weight = '4';
		await tick();
		expect(scope.weight).toBe('4');
	});

	it('stops rebuilding the removed name format list', async () => {
		const html = '<select data-person-name-handle="legal_name"></select>';
		const { form, scope } = mount(html);
		const removed = form.querySelector('select');
		const cleanup = bind('select[data-person-name-handle]');

		form.innerHTML = '';
		cleanup?.();
		removed.innerHTML = '';

		scope.legal_name.first_name.text = 'James';
		scope.legal_name.last_name.text = 'Kirk';
		await tick();
		expect(removed.innerHTML).toBe('');

		form.innerHTML = html;
		bind('select[data-person-name-handle]');
		expect(form.querySelector('select').innerHTML).toContain('Kirk');
	});
});
