<?php

declare(strict_types=1);

namespace App\Tags;

use Statamic\Facades\Antlers;
use Statamic\Tags\Tags;

/**
 * The jump-links nav on the Find-a-Doc profile pages (UAMS-Web/uams-statamic#1575).
 *
 * A pair tag around a page's sections. It renders them, collects each `<h2>` that carries a
 * `data-jump-link` attribute, in page order, and shows a nav linking to them when there are
 * at least two, as Find-a-Doc's `$jump_link_count_min` does. The list is therefore built from
 * the sections the page actually rendered, and no view restates a section's own condition.
 *
 * The attribute's value is the link text, falling back to the heading's text when empty. A
 * heading with no `id` gets one derived from that label, made unique within the content, so
 * every link reaches its heading. An `<h3>` carrying `data-jump-link-under="<label>"` is
 * listed in a submenu of the link with that label, and left out when there is none
 * (UAMS-Web/uams-statamic#2831). Submenu links do not count toward the threshold. The nav
 * markup is the shared `partials/jump_links` partial, placed where the content holds the
 * `<!--jump-links-->` marker, or before the content when it holds none.
 *
 * Usage: `{{ jump_links }} ... <!--jump-links--> ... {{ /jump_links }}`, with an optional
 * `min` parameter for the threshold (default 2).
 */
class JumpLinks extends Tags
{
    /**
     * The marker the nav replaces.
     */
    public const string MARKER = '<!--jump-links-->';

    /**
     * The fewest links that show the nav, as on Find-a-Doc.
     */
    private const int DEFAULT_MINIMUM = 2;

    /**
     * Render the wrapped sections with the jump-links nav when enough of them rendered.
     *
     * @return string The rendered content, with ids added and the nav placed.
     */
    public function index(): string
    {
        // Render the sections the tag wraps
        $content = (string) $this->parse();

        // Collect the marked headings, giving each a unique id
        [$linked, $links] = $this->collect($content);

        // Below the threshold, drop the marker and return the sections as they rendered
        $minimum = $this->params->int('min', self::DEFAULT_MINIMUM);
        if (\count($links) < $minimum) {
            return str_replace(self::MARKER, '', $content);
        }

        $content = $linked;

        // Render the nav through the shared partial, with the settings that hold its heading. The
        // cast only names the type: the concatenations below turn the parser's Stringable result
        // into a string anyway.
        // @pest-mutate-ignore: RemoveStringCast
        $nav = (string) Antlers::parse('{{ partial:jump_links :links="links" }}', [
            'links' => $links,
            'uams_fad_settings' => $this->context->get('uams_fad_settings'),
        ]);

        // Put the nav at the first marker, or before the content when there is none
        $at = strpos($content, self::MARKER);
        if ($at === false) {
            return $nav.$content;
        }

        // Drop any further markers after placing the nav at the first
        $before = substr($content, 0, $at);
        $after = str_replace(self::MARKER, '', substr($content, $at + \strlen(self::MARKER)));

        return $before.$nav.$after;
    }

    /**
     * Find the marked headings, add any missing ids, and list the links.
     *
     * An `h3` marked with `data-jump-link-under` joins the submenu of the link it names.
     *
     * @param  string  $content  The rendered sections.
     * @return array{0: string, 1: list<array{id: string, label: string, children: list<array{id: string, label: string}>}>}
     */
    private function collect(string $content): array
    {
        // The ids already in the content, so a generated one never collides
        preg_match_all('/\sid="([^"]*)"/i', $content, $existing);
        // Only presence matters: uniqueId() reads the map with isset(), which ignores the value.
        // @pest-mutate-ignore: TrueToFalse
        $taken = array_fill_keys($existing[1], true);

        // Walk each marked heading in page order
        $links = [];
        $subheadings = [];
        $replaced = preg_replace_callback(
            '/<(h2)\b([^>]*\sdata-jump-link="([^"]*)"[^>]*)>(.*?)<\/h2>|<(h3)\b([^>]*\sdata-jump-link-under="([^"]+)"[^>]*)>(.*?)<\/h3>/is',
            function (array $match) use (&$links, &$subheadings, &$taken): string {
                // An h3 names its parent; an h2 may name its own link. The pattern sets the four
                // groups of an h3 together, so the next one tells the same.
                // owner: @joshdaugherty, review: 2027-01-28
                // @pest-mutate-ignore: IncrementInteger
                $isSubheading = isset($match[5]);
                [$tag, $attributes, $named, $text] = $isSubheading
                    ? [$match[5], $match[6], $match[7], $match[8]]
                    : [$match[1], $match[2], $match[3], $match[4]];

                // Take the label from the attribute of an h2, else from the heading text
                $label = $isSubheading ? '' : trim(html_entity_decode($named, ENT_QUOTES | ENT_HTML5));
                if ($label === '') {
                    // preg_replace() returns null only when PCRE fails, so the cast only narrows the type.
                    // @pest-mutate-ignore: RemoveStringCast
                    $label = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)));
                }

                // A heading with nothing to call it is left out
                if ($label === '') {
                    return $match[0];
                }

                // Use the heading's own id, or add a unique one
                if (preg_match('/\sid="([^"]+)"/i', $attributes, $id) === 1) {
                    $headingId = $id[1];
                } else {
                    $headingId = $this->uniqueId($label, $taken);
                    $attributes .= ' id="'.$headingId.'"';
                }

                $link = ['id' => $headingId, 'label' => $label];
                if ($isSubheading) {
                    $subheadings[] = [trim(html_entity_decode($named, ENT_QUOTES | ENT_HTML5)), $link];
                } else {
                    $links[] = [...$link, 'children' => []];
                }

                return '<'.$tag.$attributes.'>'.$text.'</'.$tag.'>';
            },
            $content
        );

        // preg_replace_callback() returns null only when PCRE itself fails, which this pattern
        // does not reach, so the cast only narrows the type.
        // @pest-mutate-ignore: RemoveStringCast
        $content = (string) $replaced;

        // Put each subheading under the link it names
        foreach ($subheadings as [$parent, $link]) {
            foreach (array_keys($links) as $index) {
                if ($links[$index]['label'] === $parent) {
                    $links[$index]['children'][] = $link;

                    break;
                }
            }
        }

        return [$content, $links];
    }

    /**
     * An id derived from a label, not yet used in the content.
     *
     * @param  string  $label  The link text.
     * @param  array<string, true>  $taken  The ids in use, updated with the new one.
     */
    private function uniqueId(string $label, array &$taken): string
    {
        // Slug the label under a prefix, so it cannot start with a digit. preg_replace() returns
        // null only when PCRE fails, so the cast only narrows the type.
        // @pest-mutate-ignore: RemoveStringCast
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($label)), '-');
        $base = 'jump-'.($slug === '' ? 'section' : $slug);

        // Number it until it is free
        $candidate = $base;
        for ($n = 2; isset($taken[$candidate]); $n++) {
            $candidate = $base.'-'.$n;
        }

        // Only presence matters: the loop above reads the map with isset(), which ignores the value.
        // @pest-mutate-ignore: TrueToFalse
        $taken[$candidate] = true;

        return $candidate;
    }
}
