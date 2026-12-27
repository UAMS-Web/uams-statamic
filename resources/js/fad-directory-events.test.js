// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { SEARCH_PAUSE } from './fad-directory-events.js';
import { registerFadFilter } from './fad-filter.js';

/** The address of the page each test opens, as the events carry it. */
const PAGE = `${window.location.origin}/`;

/**
 * Mount one of the registered components on a directory of three providers, two to a page.
 *
 * @param {string} [name]  The registration to mount.
 * @returns {{ component: object, root: HTMLElement, set: (changes: Record<string, string>) => void }}
 */
function mount(name = 'fadProviderDirectory') {
	const card = (slug, region) => `<div data-fad-card data-name="${slug}" data-alpha="${slug.charAt(0)}" data-region="${region}">
		<span>${slug}</span><a href="#${slug}"><b>View profile</b></a></div>`;
	document.body.innerHTML = `<div id="root" data-fad-page-size="2">
		<input type="search" data-fad-search><div data-fad-alpha></div><select data-fad-facet="region"></select>
		${card('chapel', 'north')}${card('mccoy', 'south')}${card('mitchell', 'north')}</div>`;

	const factories = {};
	registerFadFilter({ data: (key, factory) => { factories[key] = factory; } });
	const component = factories[name]();
	const watchers = [];
	component.$root = document.getElementById('root');
	// Alpine runs this after the page has updated; there is no page update to wait for here
	component.$nextTick = (callback) => callback();
	component.$watch = (expression, callback) => watchers.push({ expression, callback });
	component.init();

	// Change values as the controls would, then run the watchers of each, as Alpine does
	const set = (changes) => {
		Object.entries(changes).forEach(([expression, value]) => {
			if (expression.startsWith('filters.')) {
				component.filters[expression.slice(8)] = value;
			} else {
				component[expression] = value;
			}
		});
		watchers.filter(({ expression }) => expression in changes).forEach(({ callback }) => callback());
	};

	return { component, root: component.$root, set };
}

describe('provider directory events (#67)', () => {
	beforeEach(() => {
		vi.useFakeTimers();
		window.history.replaceState(null, '', '/');
		window.dataLayer = [];
	});

	afterEach(() => {
		vi.useRealTimers();
		delete window.dataLayer;
	});

	it('pushes nothing when the page opens, even with filters in its address', () => {
		window.history.replaceState(null, '', '/?region=north&q=chapel');
		mount();
		vi.runAllTimers();

		expect(window.dataLayer).toEqual([]);
	});

	it('pushes an event when the search takes focus, and none for another control', () => {
		const { root } = mount();
		root.querySelector('select').dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
		expect(window.dataLayer).toEqual([]);

		root.querySelector('input').dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
		expect(window.dataLayer).toEqual([{ event: 'fad_search_focus', page_location: PAGE }]);
	});

	it('pushes one search once typing stops, without the text', () => {
		const { set } = mount();
		set({ search: 'm' });
		vi.advanceTimersByTime(SEARCH_PAUSE - 1);
		set({ search: 'mcc' });
		vi.advanceTimersByTime(SEARCH_PAUSE - 1);
		expect(window.dataLayer).toEqual([]);

		vi.advanceTimersByTime(1);
		expect(window.dataLayer).toEqual([{ event: 'fad_search', page_location: PAGE, fad_filters: '', fad_results: 1 }]);
	});

	it('pushes no search for a cleared or blank one', () => {
		const { set } = mount();
		set({ search: 'mcc' });
		set({ search: ' ' });
		vi.runAllTimers();

		expect(window.dataLayer).toEqual([]);
	});

	it('names the filters that are on, not what was chosen in them', () => {
		const { set } = mount();
		set({ 'filters.region': 'north' });
		vi.runAllTimers();
		set({ alpha: 'M' });
		vi.runAllTimers();

		expect(window.dataLayer).toEqual([
			{ event: 'fad_filter', page_location: PAGE, fad_filters: 'region', fad_results: 2 },
			{ event: 'fad_filter', page_location: PAGE, fad_filters: 'last_name_letter,region', fad_results: 1 },
		]);
	});

	it('gives the address of the page without the choices and the text in it', () => {
		window.history.replaceState(null, '', '/?region=north&q=chapel#results');
		const { set } = mount();
		set({ alpha: 'C' });
		vi.runAllTimers();

		// The page's own address still holds them, so the event has something to leave out
		expect(window.location.search).toContain('chapel');
		expect(window.dataLayer).toEqual([
			{ event: 'fad_filter', page_location: PAGE, fad_filters: 'last_name_letter,region', fad_results: 1 },
		]);
	});

	it('pushes one event for changes made together, and none once no filter is on', () => {
		const { set } = mount();
		set({ 'filters.region': 'north', 'filters.gender': '', alpha: 'M' });
		vi.runAllTimers();
		expect(window.dataLayer).toHaveLength(1);

		set({ 'filters.region': '', alpha: '' });
		vi.runAllTimers();
		expect(window.dataLayer).toHaveLength(1);
	});

	it('pushes the place of the provider whose link was followed, counted across pages', () => {
		const { component, root } = mount();
		component.goToPage(2);
		root.querySelector('a[href="#mitchell"] b').click();

		expect(window.dataLayer).toEqual([{ event: 'fad_result_select', page_location: PAGE, fad_filters: '', fad_results: 3, fad_position: 3 }]);
	});

	it('pushes nothing for a click on a card outside its link', () => {
		const { root } = mount();
		root.querySelector('span').click();

		expect(window.dataLayer).toEqual([]);
	});

	it('pushes a waiting search before the selection it led to, once', () => {
		const { root, set } = mount();
		set({ search: 'mcc' });
		root.querySelector('a[href="#mccoy"]').click();
		vi.runAllTimers();

		expect(window.dataLayer).toEqual([
			{ event: 'fad_search', page_location: PAGE, fad_filters: '', fad_results: 1 },
			{ event: 'fad_result_select', page_location: PAGE, fad_filters: '', fad_results: 1, fad_position: 1 },
		]);
	});

	it('does nothing on a page with no Tag Manager container', () => {
		delete window.dataLayer;
		const { root, set } = mount();
		set({ 'filters.region': 'north' });
		vi.runAllTimers();
		root.querySelector('a').click();

		expect(window.dataLayer).toBeUndefined();
	});

	it('leaves the page builder blocks, which share the filter, without events', () => {
		const { root, set } = mount('fadFilter');
		set({ 'filters.region': 'north' });
		vi.runAllTimers();
		root.querySelector('a').click();

		expect(window.dataLayer).toEqual([]);
	});
});
