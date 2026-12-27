/**
 * Cleans the rich text of a UAMS alert. In a module of its own, because it brings
 * DOMPurify with it: `uamsalert.js` runs on every page and imports this one only when
 * the feed has an alert to show (UAMS-Web/uams-statamic#2577).
 */

import DOMPurify from 'dompurify';

/**
 * Sanitize rich feed HTML for safe assignment to `innerHTML`. Restricted to the
 * HTML profile (no SVG / MathML) — an alert banner never needs them — which
 * strips `<script>`, inline event handlers, and `javascript:`/`data:` URLs.
 *
 * The banner renders only ordinary WordPress post-body formatting, so on top of
 * the profile we forbid interactive/form tags and the `style` attribute. Those
 * are script-free vectors the HTML profile otherwise permits: a banner-top
 * `<form><input type=password>` is survivable credential-phishing, and a
 * `style="position:fixed;inset:0"` overlay is a clickjacking / UI-redress
 * surface (or a `background:url(...)` tracking beacon). The banner never needs
 * either, so they are surplus attack surface under the compromised-feed model.
 *
 * The DOMPurify default export binds to the ambient `window` (the real browser
 * at runtime, jsdom under Vitest), so no explicit window wiring is needed here.
 *
 * @param  {string}  html  Untrusted feed HTML.
 * @return {string}        Sanitized HTML, or `""` for non-string input.
 */
export function sanitizeAlertHtml(html) {
    if (typeof html !== "string" || html === "") {
        return "";
    }

    return DOMPurify.sanitize(html, {
        USE_PROFILES: { html: true },
        FORBID_TAGS: ["form", "input", "button", "textarea", "select", "option", "label"],
        FORBID_ATTR: ["style"],
    });
}
