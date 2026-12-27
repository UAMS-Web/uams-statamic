/**
 * Loads the calculator engines only on a page that needs them (UAMS-Web/uams-statamic#2573).
 */

/** What the four engines in `calculator-engines.js` bind to. */
const ENGINE_SELECTOR = [
	'[data-calculation-type]',
	'[data-split-of]',
	'[data-calculator-reset]',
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
 * Import and register the engines when the page needs them. Call it once the document is parsed;
 * a module script always runs after that.
 *
 * @param {() => Promise<{ registerCalculatorEngines: () => void }>} [load] Replaced in tests.
 * @returns {Promise<boolean>} Whether the engines were registered.
 */
export async function loadCalculatorEngines(load = () => import('./calculator-engines.js')) {
	if (!needsCalculatorEngines(document)) return false;

	try {
		const { registerCalculatorEngines } = await load();
		registerCalculatorEngines();
	} catch (error) {
		console.error('[calculator-engines] The calculator engines could not be loaded.', error);

		return false;
	}

	return true;
}
