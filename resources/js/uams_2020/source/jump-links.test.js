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

describe('the submenus', () => {
    const mount = () => {
        document.body.innerHTML = '<nav class="jump-links"><ul class="nav navbar-nav">'
            + '<li class="nav-item dropdown"><a class="nav-link" href="#description">About</a>'
            + '<ul class="dropdown-menu"><li class="nav-item"><a class="nav-link" href="#affiliation">Affiliation</a></li></ul></li>'
            + '</ul></nav><a href="#x" id="outside">Outside</a>';

        return {
            item: document.querySelector('li.dropdown'),
            link: document.querySelector('a[href="#description"]'),
            menu: document.querySelector('.dropdown-menu'),
            outside: document.querySelector('#outside'),
        };
    };

    it('opens on hover and closes when the pointer leaves', () => {
        const { item, link, menu } = mount();
        initJumpLinks(document, { hoverCapable: true });

        item.dispatchEvent(new MouseEvent('mouseenter'));
        expect(menu.classList.contains('show')).toBe(true);
        expect(link.getAttribute('aria-expanded')).toBe('true');

        item.dispatchEvent(new MouseEvent('mouseleave'));
        expect(menu.classList.contains('show')).toBe(false);
    });

    it('opens on a first tap without following the link, and closes on a tap elsewhere', () => {
        const { link, menu, outside } = mount();
        initJumpLinks(document, { hoverCapable: false });

        const tap = new MouseEvent('click', { bubbles: true, cancelable: true });
        link.dispatchEvent(tap);
        expect(tap.defaultPrevented).toBe(true);
        expect(menu.classList.contains('show')).toBe(true);

        outside.click();
        expect(menu.classList.contains('show')).toBe(false);
    });

    it('opens with the down arrow and closes when focus leaves', () => {
        const { item, link, menu, outside } = mount();
        initJumpLinks(document, { hoverCapable: true });

        link.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        expect(document.activeElement.getAttribute('href')).toBe('#affiliation');

        item.dispatchEvent(new FocusEvent('focusout', { bubbles: true, relatedTarget: outside }));
        expect(menu.classList.contains('show')).toBe(false);
    });
});
