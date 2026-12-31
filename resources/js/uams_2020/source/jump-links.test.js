// @vitest-environment jsdom
import { beforeEach, describe, expect, it } from 'vitest';

import { initJumpLinks } from './jump-links.js';

const nav = (target) => `<nav class="jump-links">
    <button type="button" data-toggle="collapse" data-target="${target}" aria-expanded="false"></button>
    <div class="collapse navbar-collapse" id="jump-link-nav"><ul></ul></div>
</nav>`;

describe('initJumpLinks', () => {
    const button = () => document.querySelector('button');
    const menu = () => document.getElementById('jump-link-nav');

    beforeEach(() => {
        document.body.innerHTML = nav('#jump-link-nav');
    });

    it('opens the menu on a press and closes it on the next, and says which', () => {
        initJumpLinks();

        button().click();
        expect(menu().classList.contains('show')).toBe(true);
        expect(button().getAttribute('aria-expanded')).toBe('true');
        expect(button().classList.contains('collapsed')).toBe(false);

        button().click();
        expect(menu().classList.contains('show')).toBe(false);
        expect(button().getAttribute('aria-expanded')).toBe('false');
        expect(button().classList.contains('collapsed')).toBe(true);
    });

    it('leaves a button whose menu is missing, and a collapse outside the nav, alone', () => {
        document.body.innerHTML = nav('#missing') + '<button id="other" data-toggle="collapse" data-target="#jump-link-nav"></button>';

        initJumpLinks();
        button().click();
        document.getElementById('other').click();

        expect(button().getAttribute('aria-expanded')).toBe('false');
        expect(menu().classList.contains('show')).toBe(false);
    });
});
