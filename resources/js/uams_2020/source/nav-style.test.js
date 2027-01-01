// @vitest-environment node
import { describe, expect, it } from 'vitest';
import { compile } from 'sass';

const css = (name) => compile(`resources/scss/bootstrap/uams_2020/uams-supporting/${name}.scss`).css;

describe('primary menu styles match the WordPress menu (#2869)', () => {
    it('gives the phone rows the WordPress weight, height and color', () => {
        expect(css('mobile-nav')).toMatch(
            /\.mobile-nav-link \{\s*display: block;\s*padding: 0\.75rem 2rem;\s*font-weight: 500;\s*line-height: 1;\s*color: #9d2235;/,
        );
    });

    it('opens child items with a boxed plus that turns into a minus', () => {
        const output = css('mobile-nav');

        expect(output).toMatch(/submenu-toggle::before \{\s*content: "\+";/);
        expect(output).toMatch(/submenu-toggle\[aria-expanded=true\]::before \{\s*content: "-";/);
    });

    it('sizes a desktop flyout to its longest item', () => {
        expect(css('desktop-nav')).toMatch(/width: max-content;\s*min-width: 10em;\s*max-width: 20em;/);
    });
});
