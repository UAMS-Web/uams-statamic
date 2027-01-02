/**
 * Find-a-Doc facet filter — the `fadFilter` Alpine.data component (UAMS-Web/uams-statamic-archive#1242).
 *
 * Progressive enhancement for the Find-a-Doc page-builder blocks and the Areas of
 * Expertise section lists (both served by `uams-web/aether-clinical`). The provider
 * list itself is filtered and paged on the server, not here (#2777).
 *
 * A block renders a bounded, editor-curated set of cards, each carrying its facet
 * values as space-delimited term/entry slugs in `data-<facet>` attributes
 * (`data-expertise`, `data-specialty`, `data-region`). Given the facet keys, this
 * component:
 *
 * - binds each `<select>` facet control via `x-model="filters.<facet>"`;
 * - hides every card whose facets don't satisfy the active filters (AND across
 *   facets, set-membership within a facet), toggling `hidden` so a hidden card also
 *   leaves the tab order;
 * - narrows by name where a search box (`[data-fad-search]`) is rendered;
 * - reveals an empty state (`visibleCount === 0`) when nothing matches;
 * - prunes `<option>`s that no card carries, so a zero-match facet is never offered;
 * - announces the visible count through an `aria-live` region; and
 * - mirrors the active facets to the query string (`history.replaceState`) for
 *   shareable / back-button state.
 *
 * "AJAX" is a naming holdover from the WordPress theme's `admin-ajax.php` round-trip
 * — the cards are already in the DOM, so filtering is pure client-side, no request.
 * Without JavaScript the block degrades to the full static list.
 *
 * A root marked `data-fad-shared-region` (the two lists of an area of expertise page)
 * behaves as Find-a-Doc's `uamswp-region-filter.js` does instead: the region chosen in
 * one list is set in the others, it is kept in the `wp_filter_region` session cookie or
 * set by `?_filter_region=`, a choice with no match is disabled rather than removed, and
 * nothing else is written to the URL.
 *
 * The pure facet-matching / option-pruning helpers are exported for unit testing.
 */

/** The Providers block's facet keys (also the `fadFilter()` default). */
export const PROVIDER_FACET_KEYS = ['expertise', 'specialty', 'region'];

/** WordPress's session cookie for the chosen region, and its query parameter. */
export const REGION_COOKIE = 'wp_filter_region';
export const REGION_PARAM = '_filter_region';

/** Tells the other shared-region lists on the page that a filter changed. */
export const SHARED_REGION_EVENT = 'fad-shared-region';

/**
 * The region kept in the session cookie.
 *
 * @returns {string} The stored slug, '' when there is none ("any" counts as none).
 */
export function savedRegion() {
	const match = document.cookie.match(new RegExp(`(?:^|;\\s*)${REGION_COOKIE}=([^;]*)`));
	const value = match ? match[1].trim() : '';

	return value.toLowerCase() === 'any' ? '' : value;
}

/**
 * Keep a region for the next page, or forget it. The cookie has WordPress's own
 * attributes, so either site reads the other's.
 *
 * @param {string} region  A region slug taken from a filter's options, or '' to forget.
 */
export function saveRegion(region) {
	const scope = `path=/; domain=${window.location.hostname}`;

	if (region) {
		document.cookie = `${REGION_COOKIE}=${region}; ${scope}`;

		return;
	}

	document.cookie = `${REGION_COOKIE}=; expires=Thu, 01 Jan 1970 00:00:01 GMT; ${scope}`;

	// Left in the address, the parameter would bring the region back on a reload
	const url = new URL(window.location.href);

	if (url.searchParams.has(REGION_PARAM)) {
		url.searchParams.delete(REGION_PARAM);
		window.history.replaceState(null, '', url);
	}
}

/**
 * Namespace a facet key for the URL query string, so two filtering blocks on one
 * page don't cross-seed or clobber each other's state (UAMS-Web/uams-statamic-archive#1481).
 *
 * The engine's internal `filters` keys and the cards' `data-<facet>` attributes stay
 * bare (they're scoped to each block's own Alpine `$root`); only the shared URL query
 * string needs a per-instance prefix. An empty namespace keeps bare keys — the
 * single-block default and what a bare `<div x-data="fadFilter">` (no `data-fad-namespace`)
 * produces.
 *
 * @param {string} namespace  The per-instance token (e.g. the block's `module-<id>`), or ''.
 * @param {string} key  The facet key.
 * @returns {string} The query-string key, prefixed when a namespace is set.
 */
export function namespacedKey(namespace, key) {
	return namespace ? `${namespace}_${key}` : key;
}

/**
 * Parse a space-delimited slug attribute into a de-duplicated array of non-empty slugs.
 *
 * @param {string|null|undefined} value  The raw `data-<facet>` attribute value.
 * @returns {string[]} The slugs.
 */
export function parseSlugs(value) {
	return [...new Set(
		(value || '')
			.split(/\s+/)
			.map((slug) => slug.trim())
			.filter(Boolean),
	)];
}

/**
 * Read a card element's facet slug sets, keyed by facet.
 *
 * Uses `getAttribute('data-<facet>')` (not `dataset`) so a facet key with an
 * underscore maps to its literal attribute rather than a camel-cased one.
 *
 * @param {Element} card  A card root carrying `data-<facet>` attributes.
 * @param {string[]} facetKeys  The facet keys to read.
 * @returns {Record<string, string[]>} Slugs per facet key.
 */
export function cardFacets(card, facetKeys) {
	const facets = {};
	facetKeys.forEach((key) => {
		facets[key] = parseSlugs(card.getAttribute(`data-${key}`));
	});

	return facets;
}

/**
 * Whether a card's facet slug sets satisfy every active filter.
 *
 * A filter is active when its selected slug is non-empty; an active filter is
 * satisfied only when the card's slug set for that facet includes the selection.
 * Empty selections ("Any…") don't constrain (AND across facets).
 *
 * @param {Record<string, string[]>} facets  The card's slugs per facet.
 * @param {Record<string, string>} filters  The selected slug per facet.
 * @param {string[]} facetKeys  The facet keys to evaluate.
 * @returns {boolean} True when the card matches.
 */
export function facetsMatch(facets, filters, facetKeys) {
	return facetKeys.every((key) => {
		const selected = filters[key];

		if (!selected) {
			return true;
		}

		return (facets[key] || []).includes(selected);
	});
}

/**
 * Lowercase a name and drop its accents, so that a search typed without them finds
 * the name.
 *
 * @param {string|null|undefined} text  A name or a search string.
 * @returns {string}  The folded text, '' for an empty value.
 */
function foldText(text) {
	return (text || '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

/**
 * Whether a card's searchable name contains the query (case-insensitive substring).
 * An empty query never constrains.
 *
 * @param {string|null|undefined} name  The card's `data-name` value.
 * @param {string|null|undefined} query  The typed search string.
 * @returns {boolean} True when the card matches (or the query is empty).
 */
export function matchesSearch(name, query) {
	const needle = foldText(query).trim();

	if (!needle) {
		return true;
	}

	return foldText(name).includes(needle);
}

/**
 * The set of facet slugs present across every card, per facet — the basis for
 * pruning `<option>`s no card carries.
 *
 * @param {Element[]} cards  The card roots.
 * @param {string[]} facetKeys  The facet keys to collect.
 * @returns {Record<string, Set<string>>} Present slugs per facet key.
 */
export function presentSlugs(cards, facetKeys) {
	const present = {};
	facetKeys.forEach((key) => {
		present[key] = new Set();
	});

	cards.forEach((card) => {
		const facets = cardFacets(card, facetKeys);
		facetKeys.forEach((key) => {
			facets[key].forEach((slug) => present[key].add(slug));
		});
	});

	return present;
}

/**
 * Build the `fadFilter` component state object.
 *
 * @param {string[]} facetKeys  The facet keys this instance filters on.
 * @param {string} itemNoun  Singular noun for the visible-count announcement.
 * @param {string} itemNounPlural  Plural noun for the visible-count announcement.
 * @returns {object} A fresh Alpine component state object.
 */
export function createFadFilter(facetKeys, itemNoun, itemNounPlural) {
	return {
		/** The facet keys this instance filters on. */
		facetKeys,

		/** Singular / plural noun for the visible-count announcement — the Areas of
		 *  Expertise section subpages (UAMS-Web/uams-statamic-archive#1439) reuse this engine over non-provider
		 *  lists (locations, clinical resources). */
		itemNoun,
		itemNounPlural,

		/** Selected slug per facet, bound to the selects via `x-model`. */
		filters: Object.fromEntries(facetKeys.map((key) => [key, ''])),

		/** Name search (`data-fad-search`), '' when inactive. */
		search: '',

		/** Whether the region is shared and remembered (`data-fad-shared-region`), the region
		 *  the lists last agreed on, and whether a filter has changed since the page opened. */
		shared: false,
		sharedRegion: '',
		changed: false,
		onSharedChange: null,

		/** Number of cards matching the active facets and search (drives the count and
		 *  the empty state). */
		visibleCount: 0,

		/** Live-region text announcing the result count. */
		announcement: '',

		/** Per-instance URL query-string namespace, read off the Alpine root's
		 *  `data-fad-namespace` (the block's `module-<id>`); '' → bare keys (UAMS-Web/uams-statamic-archive#1481). */
		namespace: '',

		/** Wire up: read cards, detect the search box, seed from the URL, prune, first apply. */
		init() {
			this.namespace = (this.$root.dataset && this.$root.dataset.fadNamespace) || '';
			this.cards = Array.from(this.$root.querySelectorAll('[data-fad-card]'));

			// Absent on the blocks, so every path guarded by this flag is inert there.
			this.hasSearch = !! this.$root.querySelector('[data-fad-search]');

			// Seed from the URL first, then drop any seeded facet no card carries (a stale
			// or cross-block deep link). Doing this before pruning means the controls never
			// read "Any" over a hidden active filter, and pruning never removes a still-
			// selected option.
			this.shared = this.$root.hasAttribute('data-fad-shared-region') && this.facetKeys.includes('region');

			if (this.shared) {
				this.startSharedRegion();
			} else {
				this.readFromQueryString();
				this.dropAbsentFilters();
				this.pruneOptions();
			}
			this.apply();

			// Re-apply whenever any facet selection changes — the reactive contract behind
			// live filtering and the Reset button (covered in fad-filter.test.js).
			this.facetKeys.forEach((key) => {
				this.$watch(`filters.${key}`, () => {
					if (this.shared) {
						this.changeSharedFilter(key);
					}

					this.apply();
				});
			});

			if (this.hasSearch) {
				this.$watch('search', () => this.apply());
			}
		},

		/** Hide non-matching cards, update the count and announcement, sync the URL. */
		apply() {
			// Facets AND name search (inert when empty). Hidden cards also leave the tab order.
			let count = 0;

			this.cards.forEach((card) => {
				const matches = facetsMatch(cardFacets(card, this.facetKeys), this.filters, this.facetKeys)
					&& matchesSearch(card.getAttribute('data-name'), this.search);

				card.hidden = ! matches;
				count += matches ? 1 : 0;
			});

			this.visibleCount = count;
			this.announcement = `${count} ${count === 1 ? this.itemNoun : this.itemNounPlural} shown`;

			if (! this.shared) {
				this.writeToQueryString();

				return;
			}

			// WordPress narrows the choices after a change, not on the page as it opens
			if (this.changed) {
				this.disableUnmatched();
			}

			this.openFolds();
		},

		/** Take the region from the link or the cookie, say so, and listen for the other lists. */
		startSharedRegion() {
			const root = this.$root;
			const select = root.querySelector('[data-fad-facet="region"]');
			const options = Array.from(select?.options ?? []);
			const fromLink = new URLSearchParams(window.location.search).get(REGION_PARAM);
			const wanted = fromLink ?? savedRegion();

			// Every region is an option, so anything else is not a region. A region no card
			// here carries stays chosen, and the list says nothing matches, as on WordPress.
			const region = options.some((option) => option.value === wanted) ? wanted : '';

			options.forEach((option) => {
				option.dataset.fadBaseline = option.disabled ? '1' : '';
			});

			this.filters.region = region;
			this.sharedRegion = region;
			this.changed = false;

			if (region) {
				if (fromLink !== null) {
					saveRegion(region);
				}

				this.showRememberedMessage(true);
			}

			this.onSharedChange = (event) => {
				if (event.detail.source === root) {
					return;
				}

				this.showRememberedMessage(false);

				if (event.detail.region !== this.sharedRegion) {
					this.sharedRegion = event.detail.region;
					this.changed = true;
					this.filters.region = event.detail.region;
				}
			};

			window.addEventListener(SHARED_REGION_EVENT, this.onSharedChange);
		},

		/** Stop listening when Alpine removes the list. */
		destroy() {
			if (this.onSharedChange) {
				window.removeEventListener(SHARED_REGION_EVENT, this.onSharedChange);
			}
		},

		/** A select changed. A region that came from another list is already theirs. */
		changeSharedFilter(key) {
			this.changed = true;

			if (key === 'region' && this.filters.region === this.sharedRegion) {
				return;
			}

			this.shareRegion();
		},

		/** Keep this list's region and hand it to the other lists. */
		shareRegion() {
			this.sharedRegion = this.filters.region;
			this.showRememberedMessage(false);
			saveRegion(this.sharedRegion);

			window.dispatchEvent(new CustomEvent(SHARED_REGION_EVENT, {
				detail: { source: this.$root, region: this.sharedRegion },
			}));
		},

		/** The line saying the list was filtered from an earlier choice. */
		showRememberedMessage(shown) {
			const message = this.$root.querySelector('[data-fad-remembered-message]');

			if (message) {
				message.hidden = ! shown;
			}
		},

		/** Disable each choice that no card left by the other filters carries. */
		disableUnmatched() {
			this.facetKeys.forEach((key) => {
				const select = this.$root.querySelector(`[data-fad-facet="${key}"]`);
				const others = this.facetKeys.filter((other) => other !== key);
				const cards = this.cards.filter((card) => facetsMatch(cardFacets(card, others), this.filters, others));
				const present = presentSlugs(cards, [key])[key];

				Array.from(select?.options ?? []).forEach((option) => {
					option.disabled = option.dataset.fadBaseline === '1'
						|| (option.value !== '' && ! present.has(option.value));
				});
			});
		},

		/** Open the rest of a long list while a filter is set, so no match stays out of sight. */
		openFolds() {
			if (! this.facetKeys.some((key) => this.filters[key])) {
				return;
			}

			this.$root.querySelectorAll('details').forEach((fold) => {
				if (fold.querySelector('[data-fad-card]')) {
					fold.open = true;
				}
			});
		},

		/** Clear every facet selection and the search. */
		reset() {
			this.keepFocusOnReset();

			this.facetKeys.forEach((key) => {
				this.filters[key] = '';
			});
			this.search = '';

			if (this.shared) {
				this.changed = true;
				this.shareRegion();
			}
		},

		/** The "no results" message holds its own Reset button and is hidden once there are
		 *  results, so move the focus from there to the list they come back to (#2536). */
		keepFocusOnReset() {
			const list = this.cards.length ? this.cards[0].parentElement : null;

			if (! list || ! document.activeElement?.closest('.ajax-filter-message')) {
				return;
			}

			list.setAttribute('tabindex', '-1');
			list.focus();
		},

		/** Clear any seeded filter whose slug no rendered card carries. */
		dropAbsentFilters() {
			const present = presentSlugs(this.cards, this.facetKeys);

			this.facetKeys.forEach((key) => {
				if (this.filters[key] && !present[key].has(this.filters[key])) {
					this.filters[key] = '';
				}
			});
		},

		/** Remove each `<option>` (bar the "Any" default) whose slug no card carries. */
		pruneOptions() {
			const present = presentSlugs(this.cards, this.facetKeys);

			this.facetKeys.forEach((key) => {
				const select = this.$root.querySelector(`[data-fad-facet="${key}"]`);

				// Only `<select>` controls have `.options` to prune; a non-select facet
				// control (were one ever added) is left untouched rather than crashing.
				if (!select || !select.options) {
					return;
				}

				Array.from(select.options).forEach((option) => {
					if (option.value && !present[key].has(option.value)) {
						option.remove();
					}
				});
			});
		},

		/** Seed the filters and the search from the URL query string. */
		readFromQueryString() {
			if (typeof window === 'undefined') {
				return;
			}

			const params = new URLSearchParams(window.location.search);
			this.facetKeys.forEach((key) => {
				const value = params.get(namespacedKey(this.namespace, key));

				if (value) {
					this.filters[key] = value;
				}
			});

			if (this.hasSearch) {
				this.search = params.get(namespacedKey(this.namespace, 'q')) || '';
			}

		},

		/** Reflect the active filters and search in the URL without navigating. */
		writeToQueryString() {
			if (typeof window === 'undefined' || !window.history) {
				return;
			}

			const params = new URLSearchParams(window.location.search);
			this.facetKeys.forEach((key) => {
				this.writeParam(params, key, this.filters[key]);
			});

			// Only where a search box is rendered, so another `q` on the page is left alone
			if (this.hasSearch) {
				this.writeParam(params, 'q', this.search);
			}

			const query = params.toString();
			const url = query
				? `?${query}${window.location.hash}`
				: `${window.location.pathname}${window.location.hash}`;

			window.history.replaceState(null, '', url);
		},

		/** Set or delete one namespaced query-string param (empty value → delete). */
		writeParam(params, key, value) {
			const qsKey = namespacedKey(this.namespace, key);

			if (value) {
				params.set(qsKey, value);
			} else {
				params.delete(qsKey);
			}
		},
	};
}

/**
 * Register the `fadFilter` Alpine component.
 *
 * @param {{ data: (name: string, factory: Function) => void }} Alpine  The Alpine instance.
 */
export function registerFadFilter(Alpine) {
	Alpine.data(
		'fadFilter',
		(facetKeys = PROVIDER_FACET_KEYS, itemNoun = 'provider', itemNounPlural = 'providers') => createFadFilter(facetKeys, itemNoun, itemNounPlural),
	);
}
