/**
 * The engines behind calculators and calculated form fields.
 *
 * They bring the formula library `mathjs` with them, so `calculator-engines-loader.js` imports
 * this module on demand and nothing else may import it statically
 * (UAMS-Web/uams-statamic#2573).
 */

// Mirrors the Control Panel's `calculation_*` reactivity for public forms.
import { registerCalculationEngine } from '../../vendor/uams-web/aether-fieldtypes/resources/js/lib/calculation-engine.js';

// Projects one composite value (decimal pounds) into two sub-inputs (lb, oz) and back.
import { registerCompositeSplitEngine } from './composite-split-engine.js';

// Clears every variable input of a calculator when its reset button is clicked.
import { registerCalculatorResetEngine } from './calculator-reset-engine.js';

// Tells a screen reader the answer once typing has paused (#2562).
import { registerCalculatorStatusEngine } from './calculator-status-engine.js';

// Mirrors variables that share a handle across every calculator on the page.
import { registerCalculatorSyncEngine } from './calculator-sync-engine.js';

/**
 * Register the five engines. The order matters: the calculation engine writes its first results
 * before the sync engine takes each calculator's values as the shared starting point.
 */
export function registerCalculatorEngines() {
	registerCalculationEngine();
	registerCompositeSplitEngine();
	registerCalculatorResetEngine();
	registerCalculatorStatusEngine();
	registerCalculatorSyncEngine();
}
