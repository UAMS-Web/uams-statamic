/**
 * Loads the calculator engines only on a page that needs them (UAMS-Web/uams-statamic#2573).
 */

/** What the five engines in `calculator-engines.js` bind to. */
const ENGINE_SELECTOR = [
	'[data-calculation-type]',
	'[data-split-of]',
	'[data-calculator-reset]',
	'[data-calculator-status]',
	'[data-sync-handle]',
].join(', ');

/**
 * Whether the tree holds an element for one of the engines.
 *
 * A form field with a condition sits inside a `<template>` until Alpine shows it, and
 * `querySelector` does not look into a template's content, so each one is searched too.
 *
 * @param {ParentNode} root
 * @returns {boolean}
 */
export function needsCalculatorEngines(root) {
	if (root.querySelector(ENGINE_SELECTOR)) return true;

	return [...root.querySelectorAll('template')].some((template) => needsCalculatorEngines(template.content));
}

/**
 * Remember what a visitor types into a field of an engine before the engine is there.
 *
 * The fields work as soon as Alpine has started, but nobody computes, splits or shares a value
 * yet, and the engines' first run can write over one. `replay` types the last value of each field
 * again; `stop` only ends the listening.
 *
 * @returns {{ replay: () => void, stop: () => void }}
 */
function rememberTyping() {
	/** @type {Map<HTMLInputElement, string>} */
	const typed = new Map();
	const remember = ({ target }) => {
		if (!target.matches(ENGINE_SELECTOR)) return;
		// Deleted first, so that the field typed in last also comes last
		typed.delete(target);
		typed.set(target, target.value);
	};
	const stop = () => document.removeEventListener('input', remember, { capture: true });

	document.addEventListener('input', remember, { capture: true });

	return {
		stop,
		replay() {
			stop();
			typed.forEach((value, field) => {
				if (field.value !== value) field.value = value;
				field.dispatchEvent(new Event('input', { bubbles: true }));
			});
		},
	};
}

/**
 * Import and register the engines when the page needs them. Call it once the document is parsed;
 * a module script always runs after that.
 *
 * @param {() => Promise<{ registerCalculatorEngines: () => void }>} [load] Replaced in tests.
 * @returns {Promise<boolean>} Whether the engines were registered.
 */
export async function loadCalculatorEngines(load = () => import('./calculator-engines.js')) {
	if (!needsCalculatorEngines(document)) return false;

	const typing = rememberTyping();

	try {
		const { registerCalculatorEngines } = await load();
		registerCalculatorEngines();
	} catch (error) {
		typing.stop();
		console.error('[calculator-engines] The calculator engines could not be loaded.', error);

		return false;
	}

	// The engines bind in a microtask, and Alpine writes their first results in another
	setTimeout(typing.replay);

	return true;
}
