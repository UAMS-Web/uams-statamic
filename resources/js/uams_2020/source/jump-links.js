/**
 * The menu button of the "On this page" nav (`partials/_jump_links.antlers.html`).
 *
 * Replaces the part of Bootstrap 4's collapse plugin the nav used on WordPress: the
 * button toggles `.show` on the list of links, which the theme's compiled Bootstrap
 * CSS hides on a narrow screen. A wide screen shows the links whatever its state.
 *
 * @param {Document} [doc]  The owning document.
 */
export function initJumpLinks(doc = document) {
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
