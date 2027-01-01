/**
 * @vitest-environment jsdom
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { initFadLoadMore } from './fad-load-more.js';

/** jsdom lays nothing out, so sizes and places are stated. */
function measure(element, values) {
	Object.entries(values).forEach(([name, value]) => {
		Object.defineProperty(element, name, { configurable: true, get: () => (typeof value === 'function' ? value() : value) });
	});
}

const CARD = 400;

/** A related provider list of `count` cards, three to a row. */
function mount(count, { id = 'providers', button = true, style = '' } = {}) {
	const cards = Array.from({ length: count }, (_, i) => `<div class="card"><a href="/p${i}">View ${i}</a></div>`).join('');

	document.body.innerHTML = `<a href="/before">Before</a><section id="${id}" style="${style}">`
		+ `<div class="card-list-container"><div class="card-list card-list-doctors">${cards}</div></div>`
		+ (button ? '<div class="ajax-filter-load-more"><button class="btn">Load All</button></div>' : '')
		+ '</section>';

	const section = document.querySelector('section');
	const list = section.querySelector('.card-list');
	const all = [...list.querySelectorAll('.card')];
	const shown = () => all.filter((card) => !card.hidden);

	measure(list, { offsetHeight: () => Math.ceil(shown().length / 3) * (CARD + 30) });
	all.forEach((card) => measure(card, {
		offsetHeight: () => (card.hidden ? 0 : CARD),
		offsetTop: () => Math.floor(shown().indexOf(card) / 3) * (CARD + 30),
	}));

	return {
		section,
		list,
		cards: all,
		links: all.map((card) => card.querySelector('a')),
		container: section.querySelector('.card-list-container'),
		button: section.querySelector('button'),
		has: (name) => section.classList.contains(name),
	};
}

/** Let the MutationObserver report. */
const settle = () => Promise.resolve();

describe('Load All on a related provider list (#2833)', () => {
	let undo = null;

	beforeEach(() => {
		vi.useFakeTimers();
	});

	afterEach(() => {
		undo?.();
		undo = null;
		vi.useRealTimers();
		document.body.innerHTML = '';
	});

	it('closes a list taller than one row, and not a list of one row', () => {
		const long = mount(7);
		undo = initFadLoadMore();
		expect(long.has('overflow')).toBe(true);
		undo();

		const short = mount(3);
		undo = initFadLoadMore();
		expect(short.has('overflow')).toBe(false);
	});

	it('opens the whole list from the button and keeps it open on resize', () => {
		const page = mount(7);
		undo = initFadLoadMore();

		page.button.click();

		expect(page.has('expanded')).toBe(true);
		expect(page.container.style.maxHeight).toBe(`${3 * (CARD + 30) - 15}px`);

		vi.advanceTimersByTime(1000);
		window.dispatchEvent(new Event('resize'));

		expect(page.container.style.maxHeight).toBe('none');
		expect(page.has('expanded')).toBe(true);
	});

	it('moves focus to the first opened card when the button had it, and not otherwise', () => {
		const page = mount(7);
		undo = initFadLoadMore();
		page.button.focus();
		page.button.click();
		expect(document.activeElement).toBe(page.links[3]);
		undo();

		const other = mount(7);
		undo = initFadLoadMore();
		other.button.click();
		expect(document.activeElement).toBe(document.body);
	});

	it('opens at once when focus reaches a card in the closed part', () => {
		const page = mount(7);
		undo = initFadLoadMore();

		page.links[2].focus();
		expect(page.has('expanded')).toBe(false);

		page.container.scrollTop = 200;
		page.links[3].focus();

		expect(page.has('expanded')).toBe(true);
		expect(page.container.style.maxHeight).toBe('none');
		expect(page.container.scrollTop).toBe(0);
	});

	it('measures again when the filter hides or shows cards', async () => {
		const page = mount(7);
		undo = initFadLoadMore();

		page.cards.filter((card, i) => i === 0 || i > 2).forEach((card) => { card.hidden = true; });
		await settle();
		expect(page.has('overflow')).toBe(false);

		page.cards.forEach((card) => { card.hidden = false; });
		await settle();
		expect(page.has('overflow')).toBe(true);

		page.cards.forEach((card) => { card.hidden = true; });
		await settle();
		expect(page.has('overflow')).toBe(false);
	});

	it('measures again on resize and when the pictures have loaded', () => {
		const page = mount(7);
		undo = initFadLoadMore();

		['resize', 'load'].forEach((type) => {
			page.section.classList.remove('overflow');
			window.dispatchEvent(new Event(type));
			expect(page.has('overflow')).toBe(true);
		});
	});

	it('colors the fade from the section, and leaves it for a transparent one', () => {
		const painted = mount(7, { style: 'background-color: rgb(1, 2, 3)' });
		undo = initFadLoadMore();
		const fade = painted.section.querySelector('.ajax-filter-load-more').style.backgroundImage;
		expect(fade).toContain('rgba(1, 2, 3, 0)');
		expect(painted.button.style.boxShadow).toContain('rgba(1, 2, 3, 0.5)');
		undo();

		const plain = mount(7);
		undo = initFadLoadMore();
		expect(plain.section.querySelector('.ajax-filter-load-more').style.backgroundImage).toBe('');
	});

	it('leaves a list without the button, or outside #providers, as it was', () => {
		[mount(7, { button: false }), mount(7, { id: 'locations' })].forEach((page) => {
			document.body.innerHTML = page.section.outerHTML;

			expect(initFadLoadMore()).toBeNull();
			expect(document.querySelector('section').classList.contains('overflow')).toBe(false);
		});
	});

	it('closes the list only under the class the script adds, so all of it shows without script', () => {
		const styles = readFileSync(resolve('resources/scss/bootstrap/uamswp_find_a_doc/_ajax-filter.scss'), 'utf8');
		const outside = styles.replace(/&\.overflow:not\(\.expanded\) \{[\s\S]*?\n {4}\}\n/, '');

		expect(outside).not.toBe(styles);
		expect(outside).not.toContain('overflow: hidden');
	});
});
