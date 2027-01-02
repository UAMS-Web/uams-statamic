// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { PENDING_KEY, PENDING_LIFETIME, trackProviderDirectory, UPDATED_EVENT } from './fad-directory-events.js';

/** The address of the list, as the events carry it. */
const PAGE = `${window.location.origin}/provider`;

/**
 * Open the list as the server renders it for an address: the choices in the form, and the results.
 *
 * @param {string} [query]  The query string.
 * @param {string} [count]  The result count the page prints.
 * @returns {HTMLElement} The list.
 */
function open(query = '', count = '2 Providers') {
	window.history.replaceState(null, '', `/provider${query}`);
	const chosen = new URLSearchParams(query);
	const option = (name, value) => `<option value="${value}"${chosen.get(name) === value ? ' selected' : ''}>${value}</option>`;
	const box = (value) => `<input type="checkbox" name="gender[]" value="${value}"${chosen.getAll('gender[]').includes(value) ? ' checked' : ''}>`;
	const row = (slug) => `<div class="item-container"><h3><a href="#${slug}"><span class="name">${slug}</span></a></h3><p>About ${slug}</p>
		<div class="secondary"><a href="#location-${slug}">Location</a><a class="btn" href="#${slug}">Full Profile</a></div></div>`;
	document.body.innerHTML = `<div class="person-list">
		<form id="providers-filter" class="providers-filter">
			<input type="search" name="q" value="${chosen.get('q') ?? ''}"><button type="submit">Search</button>
			<select name="alpha"><option value="">Any</option>${option('alpha', 'M')}</select>
			<select name="conditions"><option value="">Any</option>${option('conditions', 'asthma')}</select>
			${box('female')}${box('male')}
		</form>
		<span class="providers-result-count">${count}</span>
		<ul class="providers-selections">
			<li><a id="remove-name" href="/provider?gender%5B0%5D=female&alpha=M">x</a></li>
			<li><a id="remove-letter" href="/provider?q=mcc&gender%5B0%5D=female">x</a></li>
			<li><a id="remove-all" href="/provider?q=mcc">x</a></li>
		</ul>
		<select name="sort" form="providers-filter"><option value="name-asc" selected>A</option><option value="name-desc">Z</option></select>
		${row('mccoy')}${row('mitchell')}
	</div>`;
	const list = document.querySelector('.person-list');
	// The browser would leave the page here; jsdom only complains that it cannot
	document.body.addEventListener('submit', (event) => event.preventDefault(), { once: true });
	list.addEventListener('click', (event) => event.preventDefault());
	trackProviderDirectory();

	return list;
}

/** The field of the form with a name, and with a value when it is one of several. */
const field = (name, value) => document.querySelector(`[name="${name}"]${value ? `[value="${value}"]` : ''}`);

/** Send the form, as the Search, Apply and Sort buttons do. */
const send = () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

describe('provider directory events (#67, #2788)', () => {
	beforeEach(() => {
		vi.useFakeTimers();
		window.sessionStorage.clear();
		window.dataLayer = [];
	});

	afterEach(() => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		delete window.dataLayer;
	});

	it('pushes nothing when the page opens, even with filters in its address', () => {
		open('?q=mcc&gender%5B%5D=female');

		expect(window.dataLayer).toEqual([]);
	});

	it('pushes an event when the search takes focus, and none for another control', () => {
		open();
		field('alpha').dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
		expect(window.dataLayer).toEqual([]);

		field('q').dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
		expect(window.dataLayer).toEqual([{ event: 'fad_search_focus', page_location: PAGE }]);
	});

	it('pushes a search on the page it opens, with the number found and without the text', () => {
		open();
		field('q').value = 'mcc';
		send();
		expect(window.dataLayer).toEqual([]);
		expect(window.sessionStorage.getItem(PENDING_KEY)).not.toContain('mcc');

		open('?q=mcc&alpha=&conditions=&sort=name-asc', '1-10 of 57 Providers');
		expect(window.dataLayer).toEqual([{ event: 'fad_search', page_location: PAGE, fad_filters: '', fad_results: 57 }]);
	});

	it('names the filters that are on, not what was chosen in them', () => {
		open('?alpha=M');
		field('conditions').value = 'asthma';
		field('gender[]', 'female').checked = true;
		send();
		expect(window.sessionStorage.getItem(PENDING_KEY)).not.toMatch(/asthma|female/);

		open('?q=&alpha=M&conditions=asthma&gender%5B%5D=female&sort=name-asc', '1 Provider');
		expect(window.dataLayer).toEqual([
			{ event: 'fad_filter', page_location: PAGE, fad_filters: 'last_name_letter,conditions,gender', fad_results: 1 },
		]);
	});

	it('pushes both events when a search and a filter are sent together', () => {
		open();
		field('q').value = 'mcc';
		field('alpha').value = 'M';
		send();
		open('?q=mcc&alpha=M', '0 Providers');

		expect(window.dataLayer.map(({ event, fad_results }) => [event, fad_results])).toEqual([['fad_search', 0], ['fad_filter', 0]]);
	});

	it.each([
		['nothing was changed', () => {}, '?q=mcc&alpha=M'],
		['only the order was changed', () => { field('sort').value = 'name-desc'; }, '?q=mcc&alpha=M&sort=name-desc'],
		['the search was cleared', () => { field('q').value = ' '; }, '?q=+&alpha=M'],
		['the last filter was taken off', () => { field('alpha').value = ''; }, '?q=mcc&alpha='],
	])('pushes nothing when %s', (_, change, next) => {
		open('?q=mcc&alpha=M');
		change();
		send();
		open(next);

		expect(window.dataLayer).toEqual([]);
	});

	it('pushes an event once, not again when the page is reloaded', () => {
		open();
		field('alpha').value = 'M';
		send();
		open('?alpha=M');
		open('?alpha=M');

		expect(window.dataLayer).toHaveLength(1);
	});

	it('forgets a search whose page did not open in time', () => {
		open();
		field('q').value = 'mcc';
		send();
		vi.advanceTimersByTime(PENDING_LIFETIME);
		open('?q=mcc');

		expect(window.dataLayer).toEqual([]);
	});

	it('pushes an event for a filter taken off while another stays on', () => {
		open('?q=mcc&alpha=M&gender%5B%5D=female').querySelector('#remove-letter').click();
		open('?q=mcc&gender%5B0%5D=female');

		expect(window.dataLayer).toEqual([{ event: 'fad_filter', page_location: PAGE, fad_filters: 'gender', fad_results: 2 }]);
	});

	it.each([
		['the name search is taken off', '#remove-name', {}],
		['the last filter is taken off', '#remove-all', {}],
		['the link opens in another tab', '#remove-letter', { ctrlKey: true }],
	])('leaves no event when %s', (_, link, keys) => {
		open('?q=mcc&alpha=M&gender%5B%5D=female').querySelector(link)
			.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, ...keys }));

		expect(window.sessionStorage.getItem(PENDING_KEY)).toBeNull();
	});

	it.each([
		['the first page', '1-10 of 57 Providers', 57, 2],
		['a later page', '11-20 of 57 Providers', 57, 12],
		['a list of one page', '7 Providers', 7, 2],
	])('pushes the place of the provider whose profile was followed, from %s', (_, count, total, position) => {
		open('?alpha=M', count).querySelector('a[href="#mitchell"] .name').click();

		expect(window.dataLayer).toEqual([
			{ event: 'fad_result_select', page_location: PAGE, fad_filters: 'last_name_letter', fad_results: total, fad_position: position },
		]);
	});

	it('counts the second button to the profile, which sits beside the locations', () => {
		open().querySelector('.secondary a.btn').click();

		expect(window.dataLayer.map((entry) => entry.event)).toEqual(['fad_result_select']);
	});

	it('pushes nothing for a click on a row outside the links to the profile', () => {
		const list = open();
		list.querySelector('.item-container p').click();
		list.querySelector('.secondary a').click();

		expect(window.dataLayer).toEqual([]);
	});

	it('pushes at once, without a number, when the browser keeps no storage', () => {
		vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('denied'); });
		vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('denied'); });
		open('?q=&alpha=M&gender%5B%5D=female').querySelector('#remove-letter').click();
		field('q').value = 'mcc';
		send();

		expect(window.dataLayer).toEqual([
			{ event: 'fad_filter', page_location: PAGE, fad_filters: 'gender' },
			{ event: 'fad_search', page_location: PAGE, fad_filters: 'last_name_letter,gender' },
		]);
	});

	it('does nothing on a page with no Tag Manager container', () => {
		delete window.dataLayer;
		const list = open();
		field('q').dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
		list.querySelector('.item-container a').click();

		expect(window.dataLayer).toBeUndefined();
	});

	it('leaves the other lists, whose forms have another class, without events', () => {
		document.body.innerHTML = '<div class="location-list"><form class="locations-filter"><input name="q"></form></div>';
		trackProviderDirectory();
		field('q').dispatchEvent(new FocusEvent('focusin', { bubbles: true }));

		expect(window.dataLayer).toEqual([]);
	});
	/** Show another view without a page load, as the add-on does, and announce it. */
	const update = (list, query, count) => {
		window.history.pushState(null, '', `/provider${query}`);
		list.querySelector('.providers-result-count').textContent = count;
		list.dispatchEvent(new CustomEvent(UPDATED_EVENT, { bubbles: true }));
	};

	it('reports a search and a filter once, when the list shows them in place', () => {
		const list = open();
		field('q').value = 'mcc';
		field('gender[]', 'female').checked = true;
		send();
		expect(window.dataLayer).toEqual([]);

		update(list, '?q=mcc&gender%5B%5D=female', '1 Providers');
		update(list, '?q=mcc&gender%5B%5D=female&sort=name-desc', '1 Providers');

		const values = { page_location: PAGE, fad_filters: 'gender', fad_results: 1 };
		expect(window.dataLayer).toEqual([{ event: 'fad_search', ...values }, { event: 'fad_filter', ...values }]);
	});

	it('pushes nothing for a view the reader did not search or filter for, such as a page link', () => {
		update(open('?gender%5B%5D=female', '12 Providers'), '?gender%5B%5D=female&page=2', '11-12 of 12 Providers');

		expect(window.dataLayer).toEqual([]);
	});

	it('forgets a search and a filter that another view replaced before they were shown', () => {
		const list = open('?gender%5B%5D=female', '12 Providers');
		field('q').value = 'mcc';
		field('alpha').value = 'M';
		send();

		// A page link clicked while the list was loading
		update(list, '?gender%5B%5D=female&page=2', '11-12 of 12 Providers');
		update(list, '?q=mcc&alpha=M&gender%5B%5D=female', '1 Providers');

		expect(window.dataLayer).toEqual([]);
	});

	it('gives a result the count, filters and place of the list as now shown', () => {
		const list = open('', '1-10 of 57 Providers');
		update(list, '?gender%5B%5D=female&page=2', '11-20 of 31 Providers');
		list.querySelector('.item-container a').click();

		expect(window.dataLayer).toEqual([
			{ event: 'fad_result_select', page_location: PAGE, fad_filters: 'gender', fad_results: 31, fad_position: 11 },
		]);
	});
});
