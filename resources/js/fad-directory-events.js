/**
 * Google Tag Manager events for the provider directory (#67).
 *
 * Pushes four named events to the page's `dataLayer`, for the site's own container to act on:
 *
 * - `fad_search_focus`: the reader put the cursor in the name search.
 * - `fad_search`: the reader stopped typing in the name search.
 * - `fad_filter`: the reader changed a filter, and at least one is on.
 * - `fad_result_select`: the reader followed a link on a provider's card.
 *
 * The events name the filters that are on, never what was chosen in them, and never the text
 * typed. A chosen condition or treatment says something about the reader's health, and the
 * container passes what it is given to outside services.
 *
 * The page's own address does hold the choices and the typed text, and a Google Analytics tag sends
 * that address with each event unless it is given another. So every event carries `page_location`,
 * the address without its query string, for the container's tags to send instead.
 *
 * Opening the page pushes nothing, whether or not its address already carries filters.
 */

/** How long typing has to stop before it counts as one search, in milliseconds. */
export const SEARCH_PAUSE = 1000;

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
 * The names of the filters that are on, in the order the page shows them.
 *
 * Text rather than a list: Tag Manager merges a list into the one an earlier event left, item by
 * item, so a shorter one would keep the old one's end.
 *
 * @param {{ facetKeys: string[], filters: Record<string, string>, alpha: string }} directory  The component.
 * @returns {string} The names, separated by commas, or ''.
 */
export function activeFilterNames(directory) {
	const names = directory.facetKeys.filter((key) => directory.filters[key]);

	return (directory.alpha ? ['last_name_letter', ...names] : names).join(',');
}

/**
 * Report what a reader does in a mounted provider directory.
 *
 * @param {object} directory  The Alpine component, after its own `init()`.
 */
export function trackDirectory(directory) {
	/** Events waiting to be pushed, by name. */
	const waiting = new Map();

	const push = (event) => {
		clearTimeout(waiting.get(event)?.timer);
		waiting.get(event)?.run();
		waiting.delete(event);
	};

	// Replace an event of the same name that is still waiting, so a burst of changes is one event
	const pushAfter = (event, delay, run) => {
		clearTimeout(waiting.get(event)?.timer);
		waiting.set(event, { run, timer: setTimeout(() => push(event), delay) });
	};

	const results = () => ({ fad_filters: activeFilterNames(directory), fad_results: directory.visibleCount });

	directory.$watch('search', () => pushAfter('fad_search', SEARCH_PAUSE, () => {
		if (directory.search.trim()) {
			pushEvent('fad_search', results());
		}
	}));

	// Wait for the current change to finish, because Reset clears every filter in turn
	const filtered = () => pushAfter('fad_filter', 0, () => {
		if (activeFilterNames(directory)) {
			pushEvent('fad_filter', results());
		}
	});
	directory.facetKeys.forEach((key) => directory.$watch(`filters.${key}`, filtered));
	directory.$watch('alpha', filtered);

	directory.$root.addEventListener('focusin', (event) => {
		if (event.target.closest('[data-fad-search]')) {
			pushEvent('fad_search_focus', {});
		}
	});

	// The Enter key on a link arrives as a click too
	directory.$root.addEventListener('click', (event) => {
		const card = event.target.closest('a[href]')?.closest('[data-fad-card]');
		if (! card) {
			return;
		}

		// Push a search that is still waiting first, because the page is about to go away
		[...waiting.keys()].forEach(push);

		const shown = Array.from(directory.$root.querySelectorAll('[data-fad-card]')).filter((item) => ! item.hidden);
		pushEvent('fad_result_select', {
			...results(),
			fad_position: (directory.page - 1) * directory.pageSize + shown.indexOf(card) + 1,
		});
	});
}
