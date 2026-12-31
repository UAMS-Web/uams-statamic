/**
 * The "Load All" button under a long related provider list (UAMS-Web/uams-statamic#2833).
 *
 * `ajaxHideContent()` and the button handler of Find-a-Doc's `uamswp-region-filter.js`: a
 * list taller than one card gets `.overflow`, which the theme closes to one row, and the
 * button adds `.expanded`. Only `#providers` with the button printed inside it is touched,
 * so without script, and on every other list, all of the cards show.
 */

/** The card gap, as the plugin allows for it. */
const GAP = 15;

/** How long the theme's `max-height` transition runs, in milliseconds. */
const TRANSITION = 1000;

/**
 * Give the fade over the button the section's own background color.
 *
 * @param {Element} more  The button's wrapper.
 * @param {string} color  The section's computed background color.
 */
function paintFade(more, color) {
	// A transparent section keeps the theme's colors
	const channels = /^rgb\(([^)]+)\)$/.exec(color)?.[1];

	if (!channels) {
		return;
	}

	more.style.backgroundImage = `linear-gradient(180deg, rgba(${channels}, 0) 0%, rgba(${channels}, 1) 75%)`;

	const button = more.querySelector('.btn');

	if (button) {
		button.style.boxShadow = `0 0 1rem 1rem rgba(${channels}, 0.5)`;
	}
}

/**
 * @param {Document} [doc]  The document to read.
 * @returns {(() => void)|null}  A function that undoes the wiring, or null with nothing to wire.
 */
export function initFadLoadMore(doc = document) {
	const section = doc.getElementById('providers');
	const more = section?.querySelector('.ajax-filter-load-more');
	const button = more?.querySelector('button');
	const container = section?.querySelector('.card-list-container');
	const list = container?.querySelector('.card-list');

	if (!button || !list) {
		return null;
	}

	const view = doc.defaultView;
	const firstCard = () => list.querySelector('.card:not([hidden])');
	let timer = 0;

	const measure = () => {
		const card = firstCard();

		section.classList.toggle('overflow', !!card && list.offsetHeight - GAP > card.offsetHeight + GAP);
	};

	const open = (animate) => {
		view.clearTimeout(timer);
		container.style.maxHeight = animate ? `${list.offsetHeight - GAP}px` : 'none';
		section.classList.add('expanded');

		// The list grows later with a wider filter or a narrower window
		if (animate) {
			timer = view.setTimeout(() => {
				container.style.maxHeight = 'none';
			}, TRANSITION);
		}
	};

	const onClick = () => {
		const hadFocus = doc.activeElement === button;
		const top = firstCard()?.offsetTop ?? 0;
		const next = Array.from(list.querySelectorAll('.card:not([hidden])'))
			.find((card) => card.offsetTop > top);

		open(true);

		// The button leaves with its focus, so the reader goes on from the first card it opened
		if (hadFocus) {
			next?.querySelector('a[href], button')?.focus({ preventScroll: true });
		}
	};

	const onFocus = (event) => {
		if (!section.classList.contains('overflow') || section.classList.contains('expanded')) {
			return;
		}

		const card = event.target.closest('.card');

		if (!card || !list.contains(card) || card.offsetTop <= firstCard().offsetTop) {
			return;
		}

		open(false);

		// The browser scrolled the closed container to reach the focused element
		container.scrollTop = 0;
		event.target.scrollIntoView?.({ block: 'nearest' });
	};

	// The filter shows and hides cards, which changes what one row is
	const observer = new view.MutationObserver(measure);

	observer.observe(list, { subtree: true, attributes: true, attributeFilter: ['hidden'] });
	button.addEventListener('click', onClick);
	section.addEventListener('focusin', onFocus);
	view.addEventListener('resize', measure);
	view.addEventListener('load', measure);
	paintFade(more, view.getComputedStyle(section).backgroundColor);
	measure();

	return () => {
		view.clearTimeout(timer);
		observer.disconnect();
		button.removeEventListener('click', onClick);
		section.removeEventListener('focusin', onFocus);
		view.removeEventListener('resize', measure);
		view.removeEventListener('load', measure);
	};
}
