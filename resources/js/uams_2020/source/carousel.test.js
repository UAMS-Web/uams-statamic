// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { createCarousel } from './carousel.js';

/**
 * Mirrors layout/page-header/_hero-content.antlers.html: a focusable multi-slide
 * carousel with indicators and prev/next controls. jsdom has no CSS transition,
 * so slides swap instantly and the index logic is directly observable.
 */
function mountCarousel(slides = 3) {
    const items = Array.from({ length: slides }, (_, i) =>
        `<div class="carousel-item${i === 0 ? ' active' : ''}"><h2>Topic ${i}</h2><a href="#topic-${i}">Read more</a></div>`).join('');
    const indicators = Array.from({ length: slides }, (_, i) =>
        `<li><button type="button" data-slide-to="${i}"${i === 0 ? ' class="active"' : ''}></button></li>`).join('');

    document.body.innerHTML = `
        <section class="carousel slide" data-keyboard="true" tabindex="0">
            <ol class="carousel-indicators">${indicators}</ol>
            <div class="carousel-inner">${items}</div>
            <a class="carousel-control-prev" role="button" data-slide="prev" href="#">prev</a>
            <a class="carousel-control-next" role="button" data-slide="next" href="#">next</a>
            <p aria-live="polite" data-carousel-status></p>
        </section>`;

    return document.querySelector('.carousel');
}

const activeIndex = (root) =>
    Array.from(root.querySelectorAll('.carousel-item')).findIndex((i) => i.classList.contains('active'));

beforeEach(() => {
    document.body.innerHTML = '';
});

describe('createCarousel', () => {
    it('returns null for a single-slide carousel', () => {
        expect(createCarousel(mountCarousel(1))).toBeNull();
    });

    it.each([
        ['the pointer reaches the next control', '[data-slide="next"]', 'pointerenter'],
        ['the pointer reaches an indicator', '[data-slide-to="1"]', 'pointerenter'],
        ['the focus enters the carousel', '[data-slide="prev"]', 'focusin'],
    ])('requests the waiting images when %s, and not before (#2575)', (_, selector, type) => {
        const root = mountCarousel();
        root.querySelectorAll('.carousel-item:not(.active)').forEach((item) => {
            item.insertAdjacentHTML('beforeend', '<img alt="" loading="lazy">');
        });
        createCarousel(root);
        expect(root.querySelectorAll('img[loading="lazy"]')).toHaveLength(2);

        root.querySelector(selector).dispatchEvent(new Event(type, { bubbles: type === 'focusin' }));

        expect(root.querySelectorAll('img[loading="lazy"]')).toHaveLength(0);
        expect(root.querySelectorAll('img[loading="eager"]')).toHaveLength(2);
    });

    it('advances to the next slide and syncs the indicator', () => {
        const root = mountCarousel();
        const carousel = createCarousel(root);

        carousel.next();

        expect(activeIndex(root)).toBe(1);
        expect(root.querySelectorAll('.carousel-indicators .active')).toHaveLength(1);
        expect(root.querySelector('[data-slide-to="1"]').classList.contains('active')).toBe(true);
    });

    it('wraps from the first slide to the last when going previous', () => {
        const root = mountCarousel();
        const carousel = createCarousel(root);

        carousel.prev();

        expect(activeIndex(root)).toBe(2);
    });

    it('wraps from the last slide to the first when going next', () => {
        const root = mountCarousel();
        const carousel = createCarousel(root);

        carousel.goTo(2);
        carousel.next();

        expect(activeIndex(root)).toBe(0);
    });

    it('jumps to a slide when its indicator is clicked', () => {
        const root = mountCarousel();
        createCarousel(root);

        root.querySelector('[data-slide-to="2"]').click();

        expect(activeIndex(root)).toBe(2);
    });

    it('advances / rewinds from the prev/next controls', () => {
        const root = mountCarousel();
        createCarousel(root);

        root.querySelector('[data-slide="next"]').click();
        expect(activeIndex(root)).toBe(1);

        root.querySelector('[data-slide="prev"]').click();
        expect(activeIndex(root)).toBe(0);
    });

    it('responds to Left/Right arrow keys on the focusable root', () => {
        const root = mountCarousel();
        createCarousel(root);

        root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
        expect(activeIndex(root)).toBe(1);

        root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft', bubbles: true }));
        expect(activeIndex(root)).toBe(0);
    });

    it('ignores arrow keys when keyboard control is disabled', () => {
        const root = mountCarousel();
        root.setAttribute('data-keyboard', 'false');
        createCarousel(root);

        root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));

        expect(activeIndex(root)).toBe(0);
    });

    it.each(['altKey', 'ctrlKey', 'metaKey', 'shiftKey'])('leaves an arrow pressed with %s to the browser', (modifier) => {
        const root = mountCarousel();
        createCarousel(root);
        const event = new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true, [modifier]: true });

        root.dispatchEvent(event);

        expect(activeIndex(root)).toBe(0);
        expect(event.defaultPrevented).toBe(false);
    });

    it('answers Space on the prev/next controls without scrolling the page', () => {
        const root = mountCarousel();
        createCarousel(root);
        const event = new KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true });

        root.querySelector('[data-slide="next"]').dispatchEvent(event);

        expect(activeIndex(root)).toBe(1);
        expect(event.defaultPrevented).toBe(true);
    });

    it('moves focus to the root when the focused link is in the outgoing slide', () => {
        const root = mountCarousel();
        createCarousel(root);
        const link = root.querySelector('.carousel-item.active a');

        link.focus();
        link.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));

        expect(activeIndex(root)).toBe(1);
        expect(document.activeElement).toBe(root);
    });

    it('leaves focus on the control that changed the slide', () => {
        const root = mountCarousel();
        createCarousel(root);
        const indicator = root.querySelector('[data-slide-to="2"]');

        indicator.focus();
        indicator.click();

        expect(activeIndex(root)).toBe(2);
        expect(document.activeElement).toBe(indicator);
        expect(indicator.getAttribute('aria-current')).toBe('true');
        expect(root.querySelector('[data-slide-to="0"]').getAttribute('aria-current')).toBe('false');
    });

    it('writes the new slide to the live region, and nothing before a change', () => {
        const root = mountCarousel();
        const carousel = createCarousel(root);
        const status = root.querySelector('[data-carousel-status]');

        expect(status.textContent).toBe('');

        carousel.next();

        expect(status.textContent).toBe('Slide 2 of 3: Topic 1');
    });

    it('names only the position when a slide has no heading', () => {
        const root = mountCarousel();
        root.querySelectorAll('h2').forEach((heading) => heading.remove());
        const carousel = createCarousel(root);

        carousel.next();

        expect(root.querySelector('[data-carousel-status]').textContent).toBe('Slide 2 of 3');
    });

    it('changes slides without a live region', () => {
        const root = mountCarousel();
        root.querySelector('[data-carousel-status]').remove();
        const carousel = createCarousel(root);

        carousel.next();

        expect(activeIndex(root)).toBe(1);
    });
});

describe('createCarousel (animated / transition branch)', () => {
    // Force the production animated path (jsdom and the CSS-less browser fixture
    // otherwise only ever hit the instant branch): report a real transition
    // duration and no reduced-motion preference.
    let realGetComputedStyle;
    let realMatchMedia;

    beforeEach(() => {
        realGetComputedStyle = window.getComputedStyle;
        realMatchMedia = window.matchMedia;
        window.getComputedStyle = () => ({ transitionDuration: '0.6s', transitionDelay: '0s' });
        window.matchMedia = () => ({ matches: false });
    });

    afterEach(() => {
        window.getComputedStyle = realGetComputedStyle;
        window.matchMedia = realMatchMedia;
        vi.useRealTimers();
    });

    it('slides via the directional classes and settles on transitionend', () => {
        const root = mountCarousel();
        const carousel = createCarousel(root);
        const items = root.querySelectorAll('.carousel-item');

        carousel.next();

        // Mid-transition: incoming positioned + sliding, active NOT yet swapped.
        expect(items[1].classList.contains('carousel-item-next')).toBe(true);
        expect(items[1].classList.contains('carousel-item-left')).toBe(true);
        expect(activeIndex(root)).toBe(0);

        items[1].dispatchEvent(new Event('transitionend'));

        // Settled: active swapped, transient classes cleared, and `sliding` reset
        // (a second advance works rather than being wedged).
        expect(activeIndex(root)).toBe(1);
        expect(items[1].classList.contains('carousel-item-next')).toBe(false);
        expect(items[1].classList.contains('carousel-item-left')).toBe(false);

        carousel.next();
        items[2].dispatchEvent(new Event('transitionend'));
        expect(activeIndex(root)).toBe(2);
    });

    it('settles via the safety timeout when transitionend never fires', () => {
        vi.useFakeTimers();
        const root = mountCarousel();
        const carousel = createCarousel(root);

        carousel.next();
        expect(activeIndex(root)).toBe(0); // still animating, no transitionend fired

        vi.advanceTimersByTime(700); // past duration (600) + 50 safety margin

        expect(activeIndex(root)).toBe(1);
    });
});
