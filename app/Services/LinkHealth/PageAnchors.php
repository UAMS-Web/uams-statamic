<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

use Dom\HTMLDocument;
use Illuminate\Support\Str;

/**
 * The named places on one page that a `#fragment` can lead to, or why they could not be read
 * (UAMS-Web/uams-statamic#176).
 *
 * Read from the HTML the server sends. A section that a script adds after the page loads is not in
 * it, which is why a missing one is worded as something to look at before changing the link.
 */
final readonly class PageAnchors
{
    /**
     * @param  array<array-key, true>  $names  Every `id`, and every `name` on a link, as keys.
     * @param  string|null  $problem  Why the page was not read, or null when it was.
     */
    private function __construct(
        private array $names,
        public ?string $problem,
    ) {}

    /**
     * Read the anchors from a page's answer.
     *
     * @param  int  $status  The answer's HTTP status.
     * @param  string  $contentType  The answer's `Content-Type` header, or an empty string.
     * @param  string  $body  The answer's body.
     * @return self The anchors, or the reason there are none to read.
     */
    public static function fromAnswer(int $status, string $contentType, string $body): self
    {
        if ($status !== 200) {
            return self::unread(sprintf('The page answered with status %d, so its sections were not checked', $status));
        }

        return self::isHtml($contentType) ? self::fromHtml($body) : self::notHtml($contentType);
    }

    /**
     * A page that could not be read.
     *
     * @param  string  $problem  Why not.
     * @return self A result that names no anchors.
     */
    public static function unread(string $problem): self
    {
        return new self([], $problem);
    }

    /**
     * An answer that is not a web page, such as a PDF, so it has no section to look for.
     *
     * @param  string  $contentType  The answer's `Content-Type` header.
     * @return self A result that names no anchors.
     */
    public static function notHtml(string $contentType): self
    {
        return self::unread(sprintf('The address is not a web page (%s), so it has no section to check', $contentType));
    }

    /**
     * Whether a `Content-Type` header names HTML.
     *
     * @param  string  $contentType  The header's value, with or without parameters.
     * @return bool True for HTML and XHTML.
     */
    public static function isHtml(string $contentType): bool
    {
        $type = Str::lower(trim(Str::before($contentType, ';')));

        return $type === 'text/html' || $type === 'application/xhtml+xml';
    }

    /**
     * Whether a fragment leads to a place on the page.
     *
     * A browser looks for the fragment as it is written and then with its percent-encoding decoded.
     *
     * @param  string  $fragment  The fragment, without its `#`.
     * @return bool True when the page has it.
     */
    public function has(string $fragment): bool
    {
        return isset($this->names[$fragment]) || isset($this->names[rawurldecode($fragment)]);
    }

    /**
     * Read the anchors from a page's HTML with the parser a browser's rules describe.
     *
     * An attribute without quotes is read, and one inside a comment or a script is not an element.
     *
     * @param  string  $html  The page's HTML.
     * @return self The anchors on it.
     */
    private static function fromHtml(string $html): self
    {
        // Read valid UTF-8 as UTF-8 even when the page does not declare it. A page in another
        // encoding is left to its own declaration.
        $encoding = mb_check_encoding($html, 'UTF-8') ? 'UTF-8' : null;
        $names = [];

        // Only a link's `name` is a place to go to; on a form field or a `meta` it means something else
        foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR, $encoding)->querySelectorAll('[id], a[name]') as $element) {
            $candidates = [
                $element->getAttribute('id'),
                $element->localName === 'a' ? $element->getAttribute('name') : null,
            ];

            foreach ($candidates as $name) {
                if ($name !== null) {
                    // Equivalent: only isset() reads the set, and it is true for false as well
                    // @pest-mutate-ignore: TrueToFalse
                    $names[$name] = true;
                }
            }
        }

        return new self($names, null);
    }
}
