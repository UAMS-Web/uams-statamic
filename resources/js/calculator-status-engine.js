/**
 * Calculator status engine (#2562).
 *
 * A calculator's answer changes while the reader is typing in another field, so a screen
 * reader says nothing. This engine writes the answer into the calculator's own
 * `[data-calculator-status]` live region, which `partials/calculator.antlers.html` renders.
 *
 * - It speaks once typing has paused, not for every key.
 * - It listens to what the reader types, so loading the page, a reset, or a value another
 *   calculator shares says nothing.
 * - It stays silent when the answer is empty or did not change, and when the reader is typing
 *   the answer.
 * - It empties the region as soon as the answer it holds may be out of date.
 */

import { registerAlpineEngine } from '../../vendor/uams-web/aether-fieldtypes/resources/js/lib/alpine-engine.js';

/** How long typing has to stop before the answer is announced, in milliseconds. */
export const ANSWER_PAUSE = 1000;

/** The part of a calculator that holds its answer. */
const ANSWER_SELECTOR = '.calculator-column--primary';

/** The text of an element, on one line. */
function textOf(element) {
	return (element?.textContent ?? '').replace(/\s+/g, ' ').trim();
}

/**
 * The answer in words, such as "Weight: 5 kg" or "Age: Weeks 3, Days 2".
 *
 * @param {Element} calculator  The `.calculator` element.
 * @returns {string} The answer, or '' while any part of it is empty.
 */
export function answerText(calculator) {
	const answer = calculator.querySelector(ANSWER_SELECTOR);
	const inputs = Array.from(answer?.querySelectorAll('input:not([type="hidden"])') ?? []);

	if (inputs.length === 0 || inputs.some((input) => input.value.trim() === '')) {
		return '';
	}

	const values = inputs.map((input) => {
		const unit = textOf(input.closest('.input-group')?.querySelector('.input-group-text'));

		return { label: textOf(input.labels[0]), value: `${input.value.trim()} ${unit}`.trim() };
	});

	const group = answer.querySelector('.calculator-composite-label');

	return group
		? `${textOf(group)}: ${values.map(({ label, value }) => `${label} ${value}`).join(', ')}`
		: `${values[0].label}: ${values[0].value}`;
}

/**
 * Announce one calculator's answer.
 *
 * @param {HTMLElement} status  The calculator's live region.
 */
export function initCalculatorStatus(status) {
	const calculator = status.closest('.calculator');

	if (!calculator) {
		return;
	}

	/** The answer before the reader began typing, or null while nobody is. */
	let before = null;
	let timer;

	const silence = () => {
		clearTimeout(timer);
		before = null;
		status.textContent = '';
	};

	// In the capture phase, so the first key is seen before Alpine works out the new answer
	document.addEventListener('input', ({ target }) => {
		if (!calculator.contains(target) || target.closest(ANSWER_SELECTOR)) {
			silence();

			return;
		}

		before ??= answerText(calculator);
		status.textContent = '';
		clearTimeout(timer);
		timer = setTimeout(() => {
			const after = answerText(calculator);

			status.textContent = after === before ? '' : after;
			before = null;
		}, ANSWER_PAUSE);
	}, { capture: true });

	document.addEventListener('click', ({ target }) => {
		if (target.closest('[data-calculator-reset]')) {
			silence();
		}
	});
}

/** Public entry. Lifecycle is shared with sibling engines via the fieldtype add-on's `registerAlpineEngine`. */
export function registerCalculatorStatusEngine() {
	registerAlpineEngine({
		selector: '[data-calculator-status]',
		boundAttr: 'calculatorStatusBound',
		init: initCalculatorStatus,
	});
}
