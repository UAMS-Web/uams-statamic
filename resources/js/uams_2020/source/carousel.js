/**
 * Framework-free hero carousel.
 *
 * Replaces Bootstrap 4's carousel plugin (`bootstrap.bundle.js`, UAMS-Web/uams-statamic-archive#1343) while
 * reusing the theme's already-compiled Bootstrap 4 carousel *CSS*: it drives the
 * same `.carousel-item.active` / `.carousel-item-{next,prev,left,right}` classes
 * Bootstrap's JS toggled, so the slide transition, indicators, and controls look
 * identical. It never auto-cycles (the hero pins `data-interval="false"` for
 * WCAG 2.2.2 — see UAMS-Web/uams-statamic-archive#604 / UAMS-Web/uams-statamic-archive#734) and supports Left/Right arrow keys on the
 * focusable root (UAMS-Web/uams-statamic-archive#736). Focus that sits in the outgoing slide moves to the
 * root, and the new slide is written to the `[data-carousel-status]` live region.
 *
 * The exported functions take their document/element so the index and
 * wrap-around logic unit-test under jsdom (where there is no CSS transition, so
 * slides swap instantly) without a real browser.
 */

/**
 * Read an element's CSS transition duration in milliseconds (0 when none).
 *
 * @param {HTMLElement} element
 * @returns {number}
 */
function getTransitionDurationMs(element) {
    const view = element.ownerDocument?.defaultView;

    if (!view || typeof view.getComputedStyle !== 'function') {
        return 0;
    }

    const { transitionDuration, transitionDelay } = view.getComputedStyle(element);
    const toMs = (value) => (value || '')
        .split(',')
        .reduce((max, part) => {
            const seconds = parseFloat(part) || 0;

            return Math.max(max, part.includes('ms') ? seconds : seconds * 1000);
        }, 0);

    return toMs(transitionDuration) + toMs(transitionDelay);
}

/**
 * Whether slide changes should animate. False under `prefers-reduced-motion`
 * or when there is no CSS transition (e.g. jsdom), so the swap happens instantly.
 *
 * @param {HTMLElement} item  A `.carousel-item`.
 * @returns {boolean}
 */
function shouldAnimate(item) {
    const view = item.ownerDocument?.defaultView;

    if (view?.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches) {
        return false;
    }

    return getTransitionDurationMs(item) > 0;
}

/**
 * Wire one `.carousel` element: prev/next controls, indicators, and (when
 * enabled) Left/Right arrow keys. Returns a controller, or `null` when the
 * element has fewer than two slides (nothing to cycle).
 *
 * @param {HTMLElement} root  The `.carousel` element.
 * @returns {{next: Function, prev: Function, goTo: Function, current: () => number}|null}
 */
export function createCarousel(root) {
    if (!root) {
        return null;
    }

    const items = Array.from(root.querySelectorAll('.carousel-item'));

    if (items.length < 2) {
        return null;
    }

    const indicators = Array.from(root.querySelectorAll('.carousel-indicators [data-slide-to]'));
    const status = root.querySelector('[data-carousel-status]');
    let sliding = false;

    const currentIndex = () => {
        const active = items.findIndex((item) => item.classList.contains('active'));

        return active === -1 ? 0 : active;
    };

    const syncIndicators = (index) => {
        indicators.forEach((indicator, i) => {
            indicator.classList.toggle('active', i === index);
            indicator.setAttribute('aria-current', i === index ? 'true' : 'false');
        });
    };

    const announce = (index) => {
        if (!status) {
            return;
        }

        const heading = items[index].querySelector('h2')?.textContent.trim();
        const position = `Slide ${index + 1} of ${items.length}`;

        status.textContent = heading ? `${position}: ${heading}` : position;
    };

    const activate = (fromEl, toEl, index) => {
        // The outgoing slide is about to be hidden, which would drop its focused link
        if (fromEl.contains(root.ownerDocument.activeElement)) {
            root.focus({ preventScroll: true });
        }

        fromEl.classList.remove('active');
        toEl.classList.add('active');
        syncIndicators(index);
        announce(index);
        sliding = false;
    };

    const goTo = (target, direction) => {
        const from = currentIndex();

        if (sliding || target === from || !items[target]) {
            return;
        }

        const dir = direction || (target > from ? 'next' : 'prev');
        const fromEl = items[from];
        const toEl = items[target];

        if (!shouldAnimate(toEl)) {
            activate(fromEl, toEl, target);

            return;
        }

        sliding = true;
        const positionClass = dir === 'next' ? 'carousel-item-next' : 'carousel-item-prev';
        const orderClass = dir === 'next' ? 'carousel-item-left' : 'carousel-item-right';

        toEl.classList.add(positionClass);
        // Force reflow so the starting position takes effect before sliding.
        void toEl.offsetHeight;
        fromEl.classList.add(orderClass);
        toEl.classList.add(orderClass);

        let settled = false;
        const finish = () => {
            if (settled) {
                return;
            }

            settled = true;
            toEl.classList.remove(positionClass, orderClass);
            fromEl.classList.remove(orderClass);
            activate(fromEl, toEl, target);
        };

        toEl.addEventListener('transitionend', finish, { once: true });
        // Safety net: if the transitionend never fires, settle anyway.
        root.ownerDocument.defaultView?.setTimeout(finish, getTransitionDurationMs(toEl) + 50);
    };

    const next = () => goTo((currentIndex() + 1) % items.length, 'next');
    const prev = () => goTo((currentIndex() - 1 + items.length) % items.length, 'prev');

    // A later slide's image waits until its slide shows. Request it as soon as a visitor
    // reaches for a control, so that the slide does not come in empty (#2575).
    const loadImages = () => {
        root.querySelectorAll('img[loading="lazy"]').forEach((image) => image.setAttribute('loading', 'eager'));
    };
    root.addEventListener('focusin', loadImages, { once: true });
    [...root.querySelectorAll('[data-slide]'), ...indicators].forEach((control) => {
        control.addEventListener('pointerenter', loadImages, { once: true });
    });

    root.querySelectorAll('[data-slide="next"]').forEach((control) => {
        control.addEventListener('click', (event) => {
            event.preventDefault();
            next();
        });
    });
    root.querySelectorAll('[data-slide="prev"]').forEach((control) => {
        control.addEventListener('click', (event) => {
            event.preventDefault();
            prev();
        });
    });
    // The controls are links with `role="button"`, and a button also answers Space
    root.querySelectorAll('a[data-slide]').forEach((control) => {
        control.addEventListener('keydown', (event) => {
            if (event.key === ' ') {
                event.preventDefault();
                control.click();
            }
        });
    });
    indicators.forEach((indicator, index) => {
        indicator.addEventListener('click', (event) => {
            event.preventDefault();
            goTo(index);
        });
    });

    if (root.getAttribute('data-keyboard') !== 'false' && root.dataset.keyboardBound !== 'true') {
        root.dataset.keyboardBound = 'true';
        root.addEventListener('keydown', (event) => {
            // Alt or Command with an arrow is the browser's own Back and Forward
            if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
                return;
            }

            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                prev();
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                next();
            }
        });
    }

    return { next, prev, goTo, current: currentIndex };
}

/**
 * Discover and wire every hero carousel on the page.
 *
 * @param {Document} [doc]  The owning document.
 * @returns {Array<ReturnType<typeof createCarousel>>}
 */
export function initCarousels(doc = document) {
    return Array.from(doc.querySelectorAll('.carousel.slide')).map((root) => createCarousel(root));
}
