/**
 * Google Tag Manager events for the provider directory (#67, #2788).
 *
 * Pushes four named events to the page's `dataLayer`, for the site's own container to act on:
 *
 * - `fad_search_focus`: the reader put the cursor in the name search.
 * - `fad_search`: the reader searched for a name.
 * - `fad_filter`: the reader changed a filter, and at least one is on.
 * - `fad_result_select`: the reader followed a link to a provider's profile.
 *
 * The server filters the list, so a search or a filter is answered by a new view of it: the list
 * updated in place, or a new page where that is not possible. Those two events are pushed once the
 * view is shown, not when the form is sent: only it knows how many providers were found, and a page
 * being left may be gone before a tag has sent anything. What waits in the tab's session storage is
 * which of the two happened, and when.
 *
 * The events name the filters that are on, never what was chosen in them, and never the text
 * typed. A chosen condition or treatment says something about the reader's health, and the
 * container passes what it is given to outside services.
 *
 * The page's own address does hold the choices and the typed text, and a Google Analytics tag sends
 * that address with each event unless it is given another. So every event carries `page_location`,
 * the address without its query string, for the container's tags to send instead.
 *
 * Opening the page pushes nothing by itself, whether or not its address already carries filters.
 *
 * The markup is the `aether-clinical` add-on's (`people/provider/_listing`).
 */

/** Where the events of a page being left wait for the page that opens next. */
export const PENDING_KEY = 'fadDirectoryPending';

/**
 * How long a search or a filter waits for its page, in milliseconds.
 *
 * A page that never opened must not be reported when the reader comes back to the list later.
 */
export const PENDING_LIFETIME = 60000;

/** The form's fields that are not filters: the name search and the order of the list. */
const NOT_FILTERS = ['q', 'sort'];

/**
 * Push one event, if the page has a `dataLayer`.
 *
 * The Tag Manager snippet in the page head creates it, so a site with no container gets nothing.
 *
 * @param {string} event  The event's name.
 * @param {Record<string, string|number>} values  What it carries.
 */
export function pushEvent(event, values) {
	if (Array.isArray(window.dataLayer)) {
		const { origin, pathname } = window.location;
		window.dataLayer.push({ event, page_location: origin + pathname, ...values });
	}
}

/**
 * A field's name without the brackets of a list, such as `gender` for `gender[]` and `gender[0]`.
 *
 * @param {string} name  The name in the form or in an address.
 * @returns {string} The filter it belongs to.
 */
const filterName = (name) => name.replace(/\[.*$/, '');

/**
 * The names of the filters that are on, in the order the form shows them.
 *
 * Text rather than a list: Tag Manager merges a list into the one an earlier event left, item by
 * item, so a shorter one would keep the old one's end.
 *
 * @param {HTMLFormElement} form  The filter form.
 * @param {FormData|URLSearchParams} chosen  The choices, from the form or from an address.
 * @returns {string} The names, separated by commas, or ''.
 */
export function activeFilterNames(form, chosen) {
	const on = new Set([...chosen].filter(([, value]) => value.trim()).map(([name]) => filterName(name)));
	const names = new Set(Array.from(form.elements, (field) => filterName(field.name)));

	return [...names]
		.filter((name) => on.has(name) && ! NOT_FILTERS.includes(name))
		.map((name) => (name === 'alpha' ? 'last_name_letter' : name))
		.join(',');
}

/**
 * Whether the reader changed a field since the page opened.
 *
 * @param {HTMLInputElement|HTMLSelectElement|HTMLButtonElement} field  One field of the form.
 * @returns {boolean}
 */
function isChanged(field) {
	if (field.type === 'checkbox') {
		return field.checked !== field.defaultChecked;
	}

	if (field.options) {
		const options = Array.from(field.options);

		return field.value !== (options.find((option) => option.defaultSelected) ?? options[0])?.value;
	}

	return field.type === 'search' && field.value.trim() !== field.defaultValue.trim();
}

/**
 * The filters in an address with their values, to tell whether a link changes any of them.
 *
 * @param {string} query  The query string.
 * @returns {string}
 */
function filtersIn(query) {
	return JSON.stringify([...new URLSearchParams(query)]
		.map(([name, value]) => [filterName(name), value])
		.filter(([name, value]) => value && ! NOT_FILTERS.includes(name))
		.map((pair) => pair.join('='))
		.sort());
}

/**
 * What was searched for and filtered in an address, to tell whether a view is the one a form or link asked for.
 *
 * It holds the choices and the typed text, so it stays in the page's memory and is never stored.
 *
 * @param {string} query  The query string.
 * @returns {string}
 */
const viewOf = (query) => JSON.stringify([new URLSearchParams(query).get('q')?.trim() ?? '', filtersIn(query)]);

/**
 * The range and the total the list prints, such as `11-20 of 57 Providers` or `7 Providers`.
 *
 * @param {Document|HTMLElement} page  Where to look.
 * @returns {{ first: number, total: number }} The place of the first provider shown, and how many were found.
 */
function shownResults(page) {
	const text = page.querySelector('.providers-result-count')?.textContent ?? '';
	const [, first, total] = /(?:(\d+)-\d+ of )?(\d+)/.exec(text) ?? [];

	return { first: Number(first ?? 1), total: Number(total ?? 0) };
}

/**
 * Leave events for the page that opens next.
 *
 * @param {string[]} events  Their names.
 * @returns {boolean} False when the browser keeps no storage for this page.
 */
function keepPending(events) {
	try {
		window.sessionStorage.setItem(PENDING_KEY, JSON.stringify({ events, at: Date.now() }));

		return true;
	} catch {
		return false;
	}
}

/**
 * Take the events the last page left, once.
 *
 * @returns {string[]} Their names; none when they waited too long.
 */
function takePending() {
	try {
		const pending = JSON.parse(window.sessionStorage.getItem(PENDING_KEY));
		window.sessionStorage.removeItem(PENDING_KEY);

		return pending && Date.now() - pending.at < PENDING_LIFETIME ? pending.events : [];
	} catch {
		return [];
	}
}

/** The add-on's event for a list that now shows another address without a page load. */
export const UPDATED_EVENT = 'aether-clinical:list-updated';

/**
 * Report what a reader does in the provider directory, when the page has one.
 *
 * @param {Document|HTMLElement} [page]  Where to look for it.
 */
export function trackProviderDirectory(page = document) {
	const form = page.querySelector('form.providers-filter');
	const list = form?.closest('.person-list');
	if (! list) {
		return;
	}

	// Read when they are used: the list can change without a page load
	const shown = () => {
		const { first, total } = shownResults(list);

		return { first, results: { fad_filters: activeFilterNames(form, new URLSearchParams(window.location.search)), fad_results: total } };
	};

	// The view the last search or filter asked for, while this page waits for it
	let asked = null;

	// Report the search or the filter that led to the view now shown
	const report = () => {
		// A page link, a sort or Back can replace a view before it is shown, which then is never reported
		const replaced = asked !== null && asked !== viewOf(window.location.search);
		asked = null;
		const pending = takePending();
		const opened = replaced ? [] : pending;
		const { results } = shown();
		if (opened.includes('fad_search') && new URLSearchParams(window.location.search).get('q')?.trim()) {
			pushEvent('fad_search', results);
		}
		if (opened.includes('fad_filter') && results.fad_filters) {
			pushEvent('fad_filter', results);
		}
	};
	report();
	list.addEventListener(UPDATED_EVENT, report);

	form.addEventListener('focusin', (event) => {
		if (event.target.name === 'q') {
			pushEvent('fad_search_focus', {});
		}
	});

	form.addEventListener('submit', () => {
		const names = activeFilterNames(form, new FormData(form));
		const changed = Array.from(form.elements).filter(isChanged).map((field) => filterName(field.name));
		const events = [];
		if (changed.includes('q') && form.elements.q.value.trim()) {
			events.push('fad_search');
		}
		if (names && changed.some((name) => ! NOT_FILTERS.includes(name))) {
			events.push('fad_filter');
		}

		if (events.length) {
			asked = viewOf(new URLSearchParams(new FormData(form)).toString());
		}

		// Without storage, push now: how many were found is not known yet
		if (events.length && ! keepPending(events)) {
			events.forEach((event) => pushEvent(event, { fad_filters: names }));
		}
	});

	list.addEventListener('click', (event) => {
		const link = event.target.closest('a[href]');

		// Removing one of several chosen filters is a change of filter too, unless it opens in another tab
		if (link?.closest('.providers-selections') && ! (event.ctrlKey || event.metaKey || event.shiftKey)) {
			const target = new URL(link.href).searchParams;
			const names = activeFilterNames(form, target);
			if (names && filtersIn(target.toString()) !== filtersIn(window.location.search)) {
				asked = viewOf(target.toString());
				if (! keepPending(['fad_filter'])) {
					pushEvent('fad_filter', { fad_filters: names });
				}
			}
		}

		// The Enter key on a link arrives as a click too. A row also links the provider's locations, in `.secondary`,
		// beside a second button to the profile.
		const row = link?.closest('.item-container');
		if (row && (! link.closest('.secondary') || link.matches('.btn'))) {
			const rows = Array.from(list.querySelectorAll('.item-container'));
			const { first, results } = shown();
			pushEvent('fad_result_select', { ...results, fad_position: first + rows.indexOf(row) });
		}
	});
}
