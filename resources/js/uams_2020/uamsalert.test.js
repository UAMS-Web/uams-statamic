// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// Importing the entry runs its top-level side effects: it reads document.body,
// appends the remote feed <script> (inert in jsdom — no network), and registers
// `window.displayAlert`. Exercising the real `displayAlert` here (not just the
// pure helpers) is what proves the banner actually renders sanitized DOM — a
// helper-only suite stays green even if a sink's sanitize wiring is reverted,
// or if the module-strict-mode entry crashes before building any banner.
import './uamsalert.js';

/**
 * Build a feed payload whose category slug matches the default `uams` site
 * status computed at import time, so `displayAlert` reaches `addElement`.
 */
function feed(overrides = {}) {
    return {
        found: 1,
        posts: [
            Object.assign(
                {
                    title: 'Campus Closure',
                    URL: 'https://news.uams.edu/weather/',
                    content: '<p>Roads are icy.</p>',
                    categories: { Alerts: { slug: 'alert-uams' } },
                },
                overrides,
            ),
        ],
    };
}

function banner() {
    return document.getElementById('uamsalert-alert-message');
}

describe('uamsalert displayAlert (integration)', () => {
    beforeEach(() => {
        // `addElement` schedules a setTimeout that reads the banner's offsetHeight;
        // fake timers keep it from firing on a removed element in a later tick.
        vi.useFakeTimers();
        const existing = banner();
        if (existing) {
            existing.remove();
        }
    });

    afterEach(() => {
        vi.clearAllTimers();
        vi.useRealTimers();
    });

    it('registers the JSONP callback on window', () => {
        expect(typeof window.displayAlert).toBe('function');
    });

    it('writes nothing to the console while rendering an alert (#1746)', async () => {
        const log = vi.spyOn(console, 'log').mockImplementation(() => {});

        try {
            await window.displayAlert(feed());
            expect(banner()).not.toBeNull();
            expect(log).not.toHaveBeenCalled();
        } finally {
            log.mockRestore();
        }
    });

    it('renders the banner without throwing (no strict-mode implicit-global crash)', async () => {
        await expect(window.displayAlert(feed())).resolves.toBeUndefined();
        expect(banner()).not.toBeNull();
    });

    it('neutralizes script and event-handler payloads in feed content', async () => {
        await window.displayAlert(feed({ content: '<p>open</p><script>alert(1)</script><img src=x onerror=alert(2)>' }));

        const text = banner().querySelector('.text-container');
        expect(text.querySelector('script')).toBeNull();
        expect(text.innerHTML).not.toMatch(/onerror/i);
        expect(text.textContent).toContain('open');
    });

    it('renders the feed title as inert text, not markup', async () => {
        await window.displayAlert(feed({ title: '<img src=x onerror=alert(1)>' }));

        const heading = banner().querySelector('h2');
        expect(heading.querySelector('img')).toBeNull();
        expect(heading.textContent).toBe('<img src=x onerror=alert(1)>');
    });

    it('names the banner by its title and adds no second h1 to the page', async () => {
        await window.displayAlert(feed());

        expect(banner().querySelector('h1')).toBeNull();
        expect(banner().querySelector('h2').textContent).toBe('Campus Closure');
        expect(banner().getAttribute('aria-label')).toBe('Campus Closure');
    });

    it.each([
        ['urgent-uams', 'alert'],
        ['alert-uams', 'alert'],
        ['fyi-uams', 'status'],
    ])('gives a %s banner the %s role, with its title and text inside', async (slug, role) => {
        await window.displayAlert(feed({ categories: { Alerts: { slug } } }));
        vi.runAllTimers();

        const region = banner().querySelector(`[role="${role}"]`);
        expect(region).not.toBeNull();
        expect(region.textContent).toContain('Campus Closure');
        expect(region.textContent).toContain('Roads are icy.');
        expect(banner().querySelectorAll('[role]')).toHaveLength(1);
    });

    it('puts an FYI banner on the page empty, and its text in afterwards, once (#2563)', async () => {
        await window.displayAlert(feed({ categories: { Alerts: { slug: 'fyi-uams' } } }));

        const region = banner().querySelector('[role="status"]');
        expect(region.childNodes).toHaveLength(0);

        vi.runAllTimers();
        expect(region.querySelectorAll('h2')).toHaveLength(1);
        expect(region.textContent).toContain('Roads are icy.');
    });

    it.each(['urgent-uams', 'alert-uams'])('puts a %s banner on the page with its text', async (slug) => {
        await window.displayAlert(feed({ categories: { Alerts: { slug } } }));

        expect(banner().querySelector('[role="alert"]').textContent).toContain('Roads are icy.');
    });

    it('rewrites a javascript: feed URL to the safe fallback on the Read More link', async () => {
        await window.displayAlert(feed({ URL: 'javascript:alert(1)', content: '<p>teaser</p><!--noteaser--><p>rest</p>' }));

        const link = banner().querySelector('a.btn');
        expect(link).not.toBeNull();
        expect(link.getAttribute('href')).toBe('#');
    });

    it('strips a credential-harvesting form and overlay style from feed content', async () => {
        await window.displayAlert(feed({
            content: '<form action="//evil.com"><input type="password"></form><div style="position:fixed;inset:0">x</div>',
        }));

        const text = banner().querySelector('.text-container');
        expect(text.querySelector('form')).toBeNull();
        expect(text.querySelector('input')).toBeNull();
        expect(text.querySelector('[style]')).toBeNull();
        // The alert's own words stay: a banner emptied by the filter would tell nobody anything
        expect(text.textContent).toContain('x');
    });
});

describe('uamsalert and its text cleaner (#2577)', () => {
    /** Load the entry anew, with a stand-in for the library that a test can watch. */
    async function loadEntry(library) {
        vi.resetModules();
        vi.doMock('dompurify', library);
        await import('./uamsalert.js');
    }

    beforeEach(() => {
        vi.useFakeTimers();
        banner()?.remove();
    });

    afterEach(() => {
        vi.clearAllTimers();
        vi.useRealTimers();
        vi.doUnmock('dompurify');
        vi.resetModules();
    });

    it('loads the cleaner for an alert of this site, and not without one', async () => {
        const library = vi.fn(() => ({ default: { sanitize: () => '<p>Cleaned.</p>' } }));
        await loadEntry(library);

        await window.displayAlert({ found: 0 });
        await window.displayAlert(feed({ categories: { Alerts: { slug: 'alert-another-site' } } }));
        expect(library).not.toHaveBeenCalled();
        expect(banner()).toBeNull();

        await window.displayAlert(feed());
        expect(library).toHaveBeenCalledOnce();
        expect(banner().querySelector('.text-container').innerHTML).toBe('<p>Cleaned.</p>');
    });

    it('shows the title and the link without the text when the cleaner cannot be loaded', async () => {
        await loadEntry(() => {
            throw new Error('offline');
        });

        await window.displayAlert(feed());

        expect(banner().querySelector('h2').textContent).toBe('Campus Closure');
        expect(banner().querySelector('a.btn').getAttribute('href')).toBe('https://news.uams.edu/weather/');
        expect(banner().textContent).not.toContain('Roads are icy.');
    });

    it('does not wait for a cleaner whose download hangs, and adds no second banner', async () => {
        let finish;
        await loadEntry(() => new Promise((resolve) => {
            finish = () => resolve({ default: { sanitize: () => '<p>Cleaned.</p>' } });
        }));

        const shown = window.displayAlert(feed());
        await vi.waitFor(() => expect(finish).toBeTypeOf('function'));
        expect(banner()).toBeNull();

        await vi.advanceTimersByTimeAsync(3000);
        await shown;
        expect(banner().querySelector('h2').textContent).toBe('Campus Closure');
        expect(banner().querySelector('a.btn')).not.toBeNull();
        expect(banner().querySelector('.text-container').innerHTML).toBe('');

        finish();
        await vi.dynamicImportSettled();
        expect(document.querySelectorAll('#uamsalert-alert-message')).toHaveLength(1);
        expect(banner().querySelector('.text-container').innerHTML).toBe('');
    });
});
