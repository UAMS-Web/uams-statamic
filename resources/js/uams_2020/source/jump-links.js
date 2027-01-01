import { closeItem, enhanceItem, wireItem } from './desktop-nav.js';

/**
 * The menu button and submenus of the "On this page" nav (`partials/_jump_links.antlers.html`).
 *
 * Replaces the part of Bootstrap 4's collapse plugin the nav used on WordPress: the
 * button toggles `.show` on the list of links, which the theme's compiled Bootstrap
 * CSS hides on a narrow screen. A wide screen shows the links whatever its state.
 *
 * An item with links under it opens them as the primary nav's dropdowns do
 * (`desktop-nav.js`): on hover, on a first tap, or with the arrow keys.
 *
 * @param {Document} [doc]  The owning document.
 */
export function initJumpLinks(doc = document, { hoverCapable } = {}) {
    initSubmenus(doc, hoverCapable ?? (doc.defaultView?.matchMedia?.('(hover: hover)')?.matches ?? true));

    doc.querySelectorAll('.jump-links [data-toggle="collapse"][data-target]').forEach((button) => {
        const menu = doc.querySelector(button.getAttribute('data-target'));

        if (!menu) {
            return;
        }

        button.addEventListener('click', () => {
            const open = menu.classList.toggle('show');

            button.classList.toggle('collapsed', !open);
            button.setAttribute('aria-expanded', String(open));
        });
    });
}

/**
 * Wire the items that hold a submenu, closing it when the reader leaves it.
 *
 * @param {Document} doc           The owning document.
 * @param {boolean}  hoverCapable  Open on hover (pointer) rather than tap (touch).
 */
function initSubmenus(doc, hoverCapable) {
    doc.querySelectorAll('.jump-links li.dropdown').forEach((item) => {
        enhanceItem(item);
        wireItem(item, { hoverCapable });

        item.addEventListener('focusout', (event) => {
            if (!item.contains(event.relatedTarget)) {
                closeItem(item);
            }
        });
        doc.addEventListener('click', (event) => {
            if (!item.contains(event.target)) {
                closeItem(item);
            }
        });
    });
}
