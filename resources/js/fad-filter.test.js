// @vitest-environment jsdom
// Accented surnames, the input under test. cspell:ignore garcía

import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import {
	PROVIDER_FACET_KEYS,
	cardFacets,
	facetsMatch,
	matchesSearch,
	namespacedKey,
	parseSlugs,
	presentSlugs,
	registerFadFilter,
} from './fad-filter.js';

/**
 * Instantiate an Alpine component object (without a real Alpine runtime) by capturing
 * the factory `registerFadFilter` registers, then invoking it — mirroring the
 * replicator-field test harness.
 *
 * @param {string[]} [facetKeys]  Facet keys to pass the factory (defaults to the providers set).
 * @returns {object} A fresh component state object.
 */
function makeComponent(facetKeys, itemNoun, itemNounPlural) {
	let factory;
	registerFadFilter({ data: (_name, registered) => { factory = registered; } });

	return facetKeys === undefined ? factory() : factory(facetKeys, itemNoun, itemNounPlural);
}

/**
 * Build a provider block DOM (an `x-data` root holding the facet selects and cards)
 * and mount the component on it: wire `$root`, stub `$watch`, and run `init()`.
 *
 * @param {Array<Record<string, string>>} cards  One object of `data-<facet>` values per card.
 * @param {Record<string, string[]>} [options]  Option slugs to render per facet select.
 * @param {string} [namespace]  Per-instance URL namespace (`data-fad-namespace`); '' → bare keys (UAMS-Web/uams-statamic-archive#1481).
 * @returns {{ component: object, root: HTMLElement }}
 */
function mount(cards, options = {}, namespace = '') {
	const selects = PROVIDER_FACET_KEYS.map((key) => {
		const opts = ['<option value="">Any</option>']
			.concat((options[key] || []).map((slug) => `<option value="${slug}">${slug}</option>`))
			.join('');

		return `<select data-fad-facet="${key}">${opts}</select>`;
	}).join('');

	const cardEls = cards.map((facets) => {
		const attrs = PROVIDER_FACET_KEYS
			.map((key) => `data-${key}="${facets[key] || ''}"`)
			.join(' ');

		return `<div class="card" data-fad-card ${attrs}></div>`;
	}).join('');

	const nsAttr = namespace ? ` data-fad-namespace="${namespace}"` : '';
	document.body.innerHTML = `<div id="root"${nsAttr}>${selects}${cardEls}</div>`;
	const root = document.getElementById('root');

	const component = makeComponent();
	component.$root = root;
	// Record the reactive watchers init() registers, so a test can assert the live-filtering
	// wiring exists and fire one to simulate Alpine reactivity (no manual apply() call).
	component.__watchers = [];
	component.$watch = (expr, cb) => component.__watchers.push({ expr, cb });
	component.init();

	return { component, root };
}

/** The card element list for a mounted root. */
function cardNodes(root) {
	return Array.from(root.querySelectorAll('[data-fad-card]'));
}

/** Simulate Alpine reactivity: run the callback init() registered for a facet key. */
function fireWatcher(component, key) {
	component.__watchers.find((w) => w.expr === `filters.${key}`).cb();
}

beforeEach(() => {
	// Reset the URL between cases so query-string assertions don't bleed.
	window.history.replaceState(null, '', '/');
});

describe('parseSlugs', () => {
	it('splits a space-delimited attribute into de-duplicated non-empty slugs', () => {
		expect(parseSlugs('cardiology  neurology cardiology')).toEqual(['cardiology', 'neurology']);
	});

	it('returns an empty array for empty / missing values', () => {
		expect(parseSlugs('')).toEqual([]);
		expect(parseSlugs(null)).toEqual([]);
		expect(parseSlugs(undefined)).toEqual([]);
		expect(parseSlugs('   ')).toEqual([]);
	});
});

describe('facetsMatch', () => {
	const facets = { expertise: ['cardiology', 'oncology'], specialty: ['surgery'], region: ['central-arkansas'] };

	it('matches when no filter is active (all "Any")', () => {
		expect(facetsMatch(facets, { expertise: '', specialty: '', region: '' }, PROVIDER_FACET_KEYS)).toBe(true);
	});

	it('matches when every active filter is in the card\'s slug set', () => {
		expect(facetsMatch(facets, { expertise: 'cardiology', specialty: '', region: 'central-arkansas' }, PROVIDER_FACET_KEYS)).toBe(true);
	});

	it('rejects when any active filter is absent from the card (AND across facets)', () => {
		expect(facetsMatch(facets, { expertise: 'cardiology', specialty: 'surgery', region: 'northwest-arkansas' }, PROVIDER_FACET_KEYS)).toBe(false);
	});

	it('rejects a facet the card does not carry at all', () => {
		const noRegion = { expertise: ['cardiology'], specialty: [], region: [] };
		expect(facetsMatch(noRegion, { expertise: '', specialty: '', region: 'central-arkansas' }, PROVIDER_FACET_KEYS)).toBe(false);
	});
});

describe('presentSlugs', () => {
	it('collects the distinct slugs present across cards, per facet', () => {
		document.body.innerHTML = `
			<div data-fad-card data-expertise="cardiology oncology" data-specialty="surgery" data-region="central-arkansas"></div>
			<div data-fad-card data-expertise="cardiology" data-specialty="" data-region="northwest-arkansas"></div>`;
		const cards = Array.from(document.querySelectorAll('[data-fad-card]'));

		const present = presentSlugs(cards, PROVIDER_FACET_KEYS);

		expect([...present.expertise].sort()).toEqual(['cardiology', 'oncology']);
		expect([...present.specialty]).toEqual(['surgery']);
		expect([...present.region].sort()).toEqual(['central-arkansas', 'northwest-arkansas']);
	});
});

describe('cardFacets', () => {
	it('reads each facet attribute by its literal name (not camel-cased dataset)', () => {
		document.body.innerHTML = '<div data-fad-card data-expertise="a b" data-specialty="c" data-region=""></div>';
		const card = document.querySelector('[data-fad-card]');

		expect(cardFacets(card, PROVIDER_FACET_KEYS)).toEqual({ expertise: ['a', 'b'], specialty: ['c'], region: [] });
	});
});

describe('fadFilter component', () => {
	it('shows every card and counts them on init with no active filter', () => {
		const { component, root } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			{ expertise: 'oncology', specialty: 'surgery', region: 'northwest-arkansas' },
		]);

		expect(component.visibleCount).toBe(2);
		expect(cardNodes(root).every((card) => card.hidden === false)).toBe(true);
		expect(component.announcement).toBe('2 providers shown');
	});

	it('announces the visible count with a custom singular/plural noun when provided (AoE sections reuse the engine)', () => {
		document.body.innerHTML = '<div id="root">'
			+ '<div data-fad-card data-region="central-arkansas"></div>'
			+ '<div data-fad-card data-region="northwest-arkansas"></div>'
			+ '</div>';

		const component = makeComponent(['region'], 'location', 'locations');
		component.$root = document.getElementById('root');
		component.__watchers = [];
		component.$watch = (expr, cb) => component.__watchers.push({ expr, cb });
		component.init();

		// Both cards visible → the custom PLURAL noun, not the "providers" default.
		expect(component.announcement).toBe('2 locations shown');

		// Narrow to one → the custom SINGULAR noun.
		component.filters.region = 'central-arkansas';
		component.apply();
		expect(component.announcement).toBe('1 location shown');
	});

	it('registers a reactive re-apply watcher for every facet (the live-filtering + reset wiring)', () => {
		// AC #1: selecting a facet narrows the cards with no reload. That only works because
		// init() registers a $watch per facet — assert it exists so deleting the loop turns red.
		const { component } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
		]);

		expect(component.__watchers.map((w) => w.expr)).toEqual([
			'filters.expertise',
			'filters.specialty',
			'filters.region',
		]);
	});

	it('re-applies and narrows the cards when a watched filter changes (via the watcher, not a manual apply)', () => {
		const { component, root } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			{ expertise: 'oncology', specialty: 'surgery', region: 'northwest-arkansas' },
		]);

		// Change the model and fire ONLY the registered watcher — the reactive path.
		component.filters.expertise = 'cardiology';
		fireWatcher(component, 'expertise');

		expect(component.visibleCount).toBe(1);
		expect(cardNodes(root)[1].hidden).toBe(true);
	});

	it('re-shows every card when reset() is followed by the watcher (Reset button wiring)', () => {
		const { component, root } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			{ expertise: 'oncology', specialty: 'surgery', region: 'northwest-arkansas' },
		]);

		component.filters.expertise = 'cardiology';
		fireWatcher(component, 'expertise');
		expect(component.visibleCount).toBe(1);

		// reset() only mutates filters; the watcher is what re-applies (as on a real page).
		component.reset();
		fireWatcher(component, 'expertise');

		expect(component.visibleCount).toBe(2);
		expect(cardNodes(root).every((card) => card.hidden === false)).toBe(true);
	});

	it('drops a seeded facet that no card carries, showing all cards (a stale or cross-block deep link)', () => {
		window.history.replaceState(null, '', '/?specialty=nonexistent-specialty');

		const { component } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			{ expertise: 'oncology', specialty: 'surgery', region: 'northwest-arkansas' },
		]);

		// The absent seed is cleared, so the block shows everything rather than an empty
		// state whose active filter is invisible in the "Any"-reading controls.
		expect(component.filters.specialty).toBe('');
		expect(component.visibleCount).toBe(2);
	});

	it('hides non-matching cards when a facet is selected, updating the count and announcement', () => {
		const { component, root } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			{ expertise: 'oncology', specialty: 'surgery', region: 'northwest-arkansas' },
		]);

		component.filters.expertise = 'cardiology';
		component.apply();

		const cards = cardNodes(root);
		expect(cards[0].hidden).toBe(false);
		expect(cards[1].hidden).toBe(true);
		expect(component.visibleCount).toBe(1);
		expect(component.announcement).toBe('1 provider shown');
	});

	it('reveals the empty state (visibleCount 0) when a combination matches nothing', () => {
		const { component } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
		]);

		component.filters.region = 'northwest-arkansas';
		component.apply();

		expect(component.visibleCount).toBe(0);
	});

	it('reset() clears every filter and shows all cards again', () => {
		const { component, root } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			{ expertise: 'oncology', specialty: 'surgery', region: 'northwest-arkansas' },
		]);

		component.filters.expertise = 'cardiology';
		component.apply();
		expect(component.visibleCount).toBe(1);

		component.reset();
		component.apply();

		expect(component.filters).toEqual({ expertise: '', specialty: '', region: '' });
		expect(component.visibleCount).toBe(2);
		expect(cardNodes(root).every((card) => card.hidden === false)).toBe(true);
	});

	it('prunes options no card carries, keeping the "Any" default and present options', () => {
		const { root } = mount(
			[
				{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			],
			{ expertise: ['cardiology', 'oncology', 'dermatology'] },
		);

		const expertiseSelect = root.querySelector('[data-fad-facet="expertise"]');
		const values = Array.from(expertiseSelect.options).map((option) => option.value);

		// The "Any" default (empty value) and the only present slug survive; the
		// two slugs no card carries are pruned.
		expect(values).toEqual(['', 'cardiology']);
	});

	it('seeds the filters from the query string on init', () => {
		window.history.replaceState(null, '', '/?expertise=oncology');

		const { component, root } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
			{ expertise: 'oncology', specialty: 'surgery', region: 'northwest-arkansas' },
		]);

		expect(component.filters.expertise).toBe('oncology');
		expect(component.visibleCount).toBe(1);
		expect(cardNodes(root)[1].hidden).toBe(false);
	});

	it('mirrors active filters to the query string and clears them when reset', () => {
		const { component } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
		]);

		component.filters.specialty = 'surgery';
		component.apply();
		expect(new URLSearchParams(window.location.search).get('specialty')).toBe('surgery');

		component.reset();
		component.apply();
		expect(window.location.search).toBe('');
	});

	it('preserves unrelated query-string params when syncing', () => {
		window.history.replaceState(null, '', '/?utm_source=news');

		const { component } = mount([
			{ expertise: 'cardiology', specialty: 'surgery', region: 'central-arkansas' },
		]);

		component.filters.expertise = 'cardiology';
		component.apply();

		const params = new URLSearchParams(window.location.search);
		expect(params.get('utm_source')).toBe('news');
		expect(params.get('expertise')).toBe('cardiology');
	});
});

describe('namespacedKey (#1481)', () => {
	it('prefixes the key when a namespace is set', () => {
		expect(namespacedKey('module-x', 'expertise')).toBe('module-x_expertise');
	});

	it('keeps the bare key when the namespace is empty (single-block default)', () => {
		expect(namespacedKey('', 'expertise')).toBe('expertise');
	});
});

describe('per-instance query namespace (#1481)', () => {
	it('seeds from its own namespaced key and ignores the bare / other-block key', () => {
		// Its own key + a bare key + another block's key all present at once.
		window.history.replaceState(null, '', '/?module-a_expertise=cardiology&expertise=oncology&module-b_expertise=oncology');

		const { component } = mount(
			[{ expertise: 'cardiology' }, { expertise: 'oncology' }],
			{ expertise: ['cardiology', 'oncology'] },
			'module-a',
		);

		// Reads module-a_expertise (cardiology), not the bare or module-b key.
		expect(component.filters.expertise).toBe('cardiology');
	});

	it('writes and clears the facet under its namespaced key only', () => {
		const { component } = mount(
			[{ expertise: 'cardiology' }],
			{ expertise: ['cardiology'] },
			'module-a',
		);

		component.filters.expertise = 'cardiology';
		component.apply();

		let params = new URLSearchParams(window.location.search);
		expect(params.get('module-a_expertise')).toBe('cardiology');
		// The bare key is never written, so a sibling block's bare state is untouched.
		expect(params.get('expertise')).toBeNull();

		component.reset();
		component.apply();

		params = new URLSearchParams(window.location.search);
		expect(params.get('module-a_expertise')).toBeNull();
	});

	it('two namespaced instances do not cross-seed from a shared URL', () => {
		window.history.replaceState(null, '', '/?module-a_expertise=cardiology&module-b_expertise=oncology');

		const { component: a } = mount([{ expertise: 'cardiology' }], { expertise: ['cardiology'] }, 'module-a');
		// mount() resets document.body but not the URL, so both read the same query string.
		const { component: b } = mount([{ expertise: 'oncology' }], { expertise: ['oncology'] }, 'module-b');

		expect(a.filters.expertise).toBe('cardiology');
		expect(b.filters.expertise).toBe('oncology');
	});
});

/** Fire the watcher init() registered for a bare (non-facet) expression. */
function fireExprWatcher(component, expr) {
	component.__watchers.find((w) => w.expr === expr).cb();
}

describe('matchesSearch', () => {
	it('is a case-insensitive substring, and an empty query never constrains', () => {
		expect(matchesSearch('Leonard McCoy', 'mcc')).toBe(true);
		expect(matchesSearch('Leonard McCoy', 'KIRK')).toBe(false);
		expect(matchesSearch('Leonard McCoy', '')).toBe(true);
		expect(matchesSearch('Leonard McCoy', '   ')).toBe(true);
		expect(matchesSearch(null, 'anything')).toBe(false);
	});

	it('finds an accented name by its plain letters', () => {
		expect(matchesSearch('hikaru garcía', 'Garcia')).toBe(true);
		expect(matchesSearch('hikaru garcia', 'García')).toBe(true);
		expect(matchesSearch('hikaru garcía', 'gomez')).toBe(false);
	});
});

describe('AoE section filter instance (#1490)', () => {
	// The Areas of Expertise section subpages reuse the same `createFadFilter` engine, but
	// with a wider optional facet set (patient types / gender / languages / location type) and
	// a free-text search box gated on `[data-fad-search]`. Prove the AoE-shaped instance narrows
	// by both a new facet and the search box (the block tests cover the shared helpers).
	const AOE_PROVIDER_KEYS = ['specialty', 'region', 'expertise', 'patient_types', 'gender', 'language'];

	/** Mount an AoE provider-section fadFilter carrying a search box + a `patient_types` facet. */
	function mountAoeProviders(cards) {
		const search = '<input type="search" data-fad-search>';
		const patientTypes = '<select data-fad-facet="patient_types"><option value="">Any</option>'
			+ '<option value="children">children</option><option value="adults">adults</option></select>';
		const cardEls = cards.map((card) => {
			const attrs = Object.entries(card).map(([key, value]) => `data-${key}="${value}"`).join(' ');

			return `<div class="card" data-fad-card ${attrs}></div>`;
		}).join('');

		document.body.innerHTML = `<div id="root">${search}${patientTypes}${cardEls}</div>`;
		const root = document.getElementById('root');

		const component = makeComponent(AOE_PROVIDER_KEYS, 'provider', 'providers');
		component.$root = root;
		component.__watchers = [];
		component.$watch = (expr, cb) => component.__watchers.push({ expr, cb });
		component.init();

		return { component, root };
	}

	it('narrows by free-text search over data-name (the AoE section search box)', () => {
		const { component, root } = mountAoeProviders([
			{ name: 'leonard mccoy', patient_types: 'children' },
			{ name: 'christine chapel', patient_types: 'adults' },
		]);
		const cards = Array.from(root.querySelectorAll('[data-fad-card]'));

		expect(cards.every((card) => !card.hidden)).toBe(true);

		component.search = 'mccoy';
		fireExprWatcher(component, 'search');

		expect(component.visibleCount).toBe(1);
		expect(cards[0].hidden).toBe(false);
		expect(cards[1].hidden).toBe(true);
	});

	it('narrows by an optional facet (patient_types) added for AoE providers', () => {
		const { component, root } = mountAoeProviders([
			{ name: 'leonard mccoy', patient_types: 'children' },
			{ name: 'christine chapel', patient_types: 'adults' },
		]);
		const cards = Array.from(root.querySelectorAll('[data-fad-card]'));

		component.filters.patient_types = 'children';
		fireWatcher(component, 'patient_types');

		expect(component.visibleCount).toBe(1);
		expect(cards[0].hidden).toBe(false);
		expect(cards[1].hidden).toBe(true);
	});
	it('seeds the search from the query string and writes it back, leaving other parameters', () => {
		window.history.replaceState(null, '', '/?q=mccoy&page=2&sort=name-desc');

		const { component } = mountAoeProviders([{ name: 'leonard mccoy' }, { name: 'christine chapel' }]);

		expect(component.search).toBe('mccoy');
		expect(component.visibleCount).toBe(1);

		component.search = '';
		fireExprWatcher(component, 'search');

		expect(window.location.search).toBe('?page=2&sort=name-desc');
	});

	it('reset() clears the search, and moves the focus from the "no results" message to the list', () => {
		const { component, root } = mountAoeProviders([{ name: 'leonard mccoy' }, { name: 'christine chapel' }]);
		root.insertAdjacentHTML('beforeend', '<p class="ajax-filter-message"><button id="reset"></button></p><button id="other-reset"></button>');

		component.search = 'nobody';
		fireExprWatcher(component, 'search');
		expect(component.visibleCount).toBe(0);

		document.getElementById('other-reset').focus();
		component.reset();
		expect(document.activeElement.id).toBe('other-reset');

		document.getElementById('reset').focus();
		component.reset();
		expect(component.search).toBe('');
		expect(document.activeElement).toBe(root);
	});
});

describe('a block with no search box', () => {
	it('leaves a q parameter it did not write', () => {
		window.history.replaceState(null, '', '/?q=kept');

		mount([{ expertise: 'cardiology' }]);

		expect(window.location.search).toBe('?q=kept');
	});
});

describe('shared region of an area of expertise page (#2830)', () => {
	const REGIONS = ['central', 'north', 'south'];

	const mounted = [];

	/** One list as `aether-clinical` prints it, every region an option and `south` carried by no card. */
	function list(namespace, facetKeys, cards, { fold = 0 } = {}) {
		const titles = facetKeys.includes('specialty')
			? '<select data-fad-facet="specialty"><option value="">Any Clinical Title</option><option value="doctor">doctor</option><option value="nurse">nurse</option></select>'
			: '';
		const carried = new Set(cards.flatMap((card) => (card.region || '').split(' ')));
		const regions = REGIONS
			.map((slug) => `<option value="${slug}"${carried.has(slug) ? '' : ' disabled'}>${slug}</option>`)
			.join('');
		const card = (c) => `<div data-fad-card data-specialty="${c.specialty || ''}" data-region="${c.region || ''}"></div>`;
		const folded = fold ? `<details><summary>Load all providers</summary>${cards.slice(-fold).map(card).join('')}</details>` : '';

		const root = document.createElement('div');
		root.dataset.fadNamespace = namespace;
		root.setAttribute('data-fad-shared-region', '');
		root.innerHTML = `${titles}<select data-fad-facet="region"><option value="">Any Region</option>${regions}</select>`
			+ '<p data-fad-remembered-message hidden></p>'
			+ cards.slice(0, cards.length - fold).map(card).join('') + folded;
		document.body.appendChild(root);

		return root;
	}

	function start(root, facetKeys) {
		const component = makeComponent(facetKeys, 'item', 'items');
		component.$root = root;
		component.__watchers = [];
		component.$watch = (expr, cb) => component.__watchers.push({ expr, cb });
		component.init();
		mounted.push(component);

		return component;
	}

	/** Alpine runs a watcher when its value changes, so run each one a change reaches. */
	function choose(component, key, value) {
		component.filters[key] = value;
		fireWatcher(component, key);
		mounted.filter((other) => other !== component).forEach((other) => {
			if (other.__region !== other.filters.region) {
				fireWatcher(other, 'region');
			}
		});
		mounted.forEach((each) => { each.__region = each.filters.region; });
	}

	function page(options = {}) {
		const providers = list('provider', ['specialty', 'region'], [
			{ specialty: 'doctor', region: 'central' },
			{ specialty: 'nurse', region: 'north' },
		], options);
		const locations = list('location', ['region'], [{ region: 'central' }]);
		const a = start(providers, ['specialty', 'region']);
		const b = start(locations, ['region']);
		mounted.forEach((each) => { each.__region = each.filters.region; });

		return { providers, locations, a, b };
	}

	const option = (root, key, value) => root.querySelector(`[data-fad-facet="${key}"] option[value="${value}"]`);
	const message = (root) => root.querySelector('[data-fad-remembered-message]');
	const clearCookie = () => {
		document.cookie = `wp_filter_region=; expires=Thu, 01 Jan 1970 00:00:01 GMT; path=/; domain=${window.location.hostname}`;
		document.cookie = 'wp_filter_region=; expires=Thu, 01 Jan 1970 00:00:01 GMT; path=/';
	};

	beforeEach(() => {
		document.body.innerHTML = '';
		clearCookie();
	});

	afterEach(() => {
		mounted.splice(0).forEach((component) => component.destroy());
		clearCookie();
	});

	it('opens unfiltered, with no message and the unused region disabled', () => {
		const { providers, a, b } = page();

		expect([a.visibleCount, b.visibleCount]).toEqual([2, 1]);
		expect(option(providers, 'region', 'south').disabled).toBe(true);
		expect(message(providers).hidden).toBe(true);
		expect(window.location.search).toBe('');
	});

	it('sets the region of the other list, keeps it in the cookie and writes nothing to the URL', () => {
		const { a, b } = page();

		choose(a, 'region', 'north');

		expect(b.filters.region).toBe('north');
		expect([a.visibleCount, b.visibleCount]).toEqual([1, 0]);
		expect(document.cookie).toContain('wp_filter_region=north');
		expect(window.location.search).toBe('');

		choose(b, 'region', 'central');

		expect(a.filters.region).toBe('central');
		expect(document.cookie).toContain('wp_filter_region=central');
	});

	it('opens with the saved region and says so, then hides the message on any change', () => {
		document.cookie = 'wp_filter_region=central; path=/';

		const { providers, locations, a, b } = page();

		expect([a.filters.region, b.filters.region]).toEqual(['central', 'central']);
		expect([message(providers).hidden, message(locations).hidden]).toEqual([false, false]);

		choose(a, 'specialty', 'doctor');

		expect([message(providers).hidden, message(locations).hidden]).toEqual([true, true]);
	});

	it('leaves a saved region that the page has but no card carries chosen, as WordPress does', () => {
		document.cookie = 'wp_filter_region=south; path=/';

		const { a, b } = page();

		expect([a.filters.region, a.visibleCount, b.visibleCount]).toEqual(['south', 0, 0]);
	});

	it('ignores a saved value that is not a region', () => {
		document.cookie = 'wp_filter_region=atlantis; path=/';

		const { providers, a } = page();

		expect([a.filters.region, a.visibleCount]).toEqual(['', 2]);
		expect(message(providers).hidden).toBe(true);
	});

	it('takes the region of the link over the saved one, and keeps it', () => {
		document.cookie = 'wp_filter_region=central; path=/';
		window.history.replaceState(null, '', '/?_filter_region=north');

		const { providers, a } = page();

		expect(a.filters.region).toBe('north');
		expect(message(providers).hidden).toBe(false);
		expect(document.cookie).toContain('wp_filter_region=north');
	});

	it('clears both lists, the cookie and the link parameter on Reset, keeping the other title', () => {
		window.history.replaceState(null, '', '/?_filter_region=central&page=2');
		const { a, b } = page();
		choose(a, 'specialty', 'doctor');

		b.reset();
		fireWatcher(a, 'region');

		expect([a.filters.region, b.filters.region, a.filters.specialty]).toEqual(['', '', 'doctor']);
		expect(document.cookie).not.toContain('wp_filter_region');
		expect(window.location.search).toBe('?page=2');
	});

	it('disables the choices the other filter leaves no card for, and enables them again', () => {
		const { providers, locations, a } = page();

		choose(a, 'specialty', 'doctor');

		expect(option(providers, 'region', 'north').disabled).toBe(true);
		expect(option(providers, 'region', 'central').disabled).toBe(false);
		expect(option(providers, 'region', '').disabled).toBe(false);

		choose(a, 'specialty', '');

		expect(option(providers, 'region', 'north').disabled).toBe(false);
		expect(option(providers, 'region', 'south').disabled).toBe(true);

		choose(a, 'region', 'north');

		expect(option(providers, 'specialty', 'doctor').disabled).toBe(true);
		expect(option(providers, 'specialty', 'nurse').disabled).toBe(false);
		// The location list has only its region filter, so its choices stay as printed
		expect(option(locations, 'region', 'central').disabled).toBe(false);
		expect(providers.querySelectorAll('option')).toHaveLength(7);
	});

	it('opens the rest of a long list while a filter is set', () => {
		const { providers, a } = page({ fold: 1 });
		const fold = providers.querySelector('details');

		expect(fold.open).toBe(false);

		choose(a, 'region', 'north');

		expect(fold.open).toBe(true);
	});

	it('stops listening once the list is removed', () => {
		const { a, b } = page();

		b.destroy();
		choose(a, 'region', 'north');

		expect(b.sharedRegion).toBe('');
	});
});
