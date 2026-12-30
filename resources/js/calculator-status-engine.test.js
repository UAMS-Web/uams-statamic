// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { ANSWER_PAUSE, answerText, initCalculatorStatus } from './calculator-status-engine.js';

/** One calculator as the partials render it: a weight in pounds, and its answer. */
function calculator(id, answer) {
	return `<div class="calculator" id="${id}">
		<div class="calculator-column--inputs"><input id="${id}-pounds"></div>
		<div class="calculator-column--primary">${answer}</div>
		<button data-calculator-reset="local"></button>
		<div role="status" data-calculator-status></div>
	</div>`;
}

const scalar = (id) => `<label for="${id}-answer">Weight</label>
	<div class="input-group"><input id="${id}-answer" readonly><div class="input-group-append">
		<span class="input-group-text">kg</span>
	</div></div>`;

const split = `<div role="group"><div class="calculator-composite-label">Age</div>
	<input id="weeks" value="3"><label for="weeks">Weeks</label>
	<input id="days" value="2"><label for="days">Days</label>
	<input type="hidden" value="3.3"></div>`;

const element = (id) => document.getElementById(id);
const status = (id) => element(id).querySelector('[data-calculator-status]').textContent;

/** Type in a field, then set the answers that Alpine would work out from it. */
function type(field, answers = {}) {
	element(field).dispatchEvent(new Event('input', { bubbles: true }));
	Object.entries(answers).forEach(([id, value]) => {
		element(`${id}-answer`).value = value;
	});
}

beforeEach(() => {
	vi.useFakeTimers();
	document.body.innerHTML = calculator('kirk', scalar('kirk')) + calculator('spock', scalar('spock'));
	document.querySelectorAll('[data-calculator-status]').forEach(initCalculatorStatus);
});

afterEach(() => {
	vi.useRealTimers();
});

describe('answerText', () => {
	it('gives the label, value and unit, and nothing while the answer is empty', () => {
		expect(answerText(element('kirk'))).toBe('');

		element('kirk-answer').value = '5';
		expect(answerText(element('kirk'))).toBe('Weight: 5 kg');
	});

	it('gives every part of a split answer, and nothing while a part is empty', () => {
		document.body.innerHTML = calculator('scott', split);
		expect(answerText(element('scott'))).toBe('Age: Weeks 3, Days 2');

		element('days').value = '';
		expect(answerText(element('scott'))).toBe('');
	});

	it('gives nothing for a calculator without an answer', () => {
		document.body.innerHTML = calculator('scott', '');

		expect(answerText(element('scott'))).toBe('');
	});
});

describe('calculator status', () => {
	it('says nothing on load', () => {
		vi.runAllTimers();

		expect(status('kirk')).toBe('');
	});

	it('announces the answer once, after typing pauses', () => {
		type('kirk-pounds', { kirk: '1' });
		vi.advanceTimersByTime(ANSWER_PAUSE - 1);
		type('kirk-pounds', { kirk: '5' });
		vi.advanceTimersByTime(ANSWER_PAUSE - 1);
		expect(status('kirk')).toBe('');

		vi.advanceTimersByTime(1);
		expect(status('kirk')).toBe('Weight: 5 kg');
	});

	it('says nothing when the answer is the same as before', () => {
		element('kirk-answer').value = '5';
		type('kirk-pounds', { kirk: '5' });
		vi.runAllTimers();

		expect(status('kirk')).toBe('');
	});

	it('speaks only in the calculator in use, and drops an older answer in the others', () => {
		type('spock-pounds', { spock: '4' });
		vi.runAllTimers();
		expect(status('spock')).toBe('Weight: 4 kg');

		type('kirk-pounds', { kirk: '5', spock: '5' });
		vi.runAllTimers();
		expect(status('kirk')).toBe('Weight: 5 kg');
		expect(status('spock')).toBe('');
	});

	it('says nothing when the reader types the answer', () => {
		type('kirk-answer', { kirk: '5' });
		vi.runAllTimers();

		expect(status('kirk')).toBe('');
	});

	it('says nothing after a reset, and drops the last answer', () => {
		type('kirk-pounds', { kirk: '5' });
		vi.runAllTimers();
		type('kirk-pounds', { kirk: '6' });
		element('kirk').querySelector('button').click();
		vi.runAllTimers();
		expect(status('kirk')).toBe('');

		type('kirk-pounds', { kirk: '7' });
		vi.runAllTimers();
		element('spock').querySelector('button').click();
		expect(status('kirk')).toBe('');
	});
});
