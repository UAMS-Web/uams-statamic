<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

use Illuminate\Support\Str;

/**
 * Check that the section a link names is on the page it leads to (UAMS-Web/uams-statamic#176).
 *
 * A link to `page#admissions` drops its reader at the top of the page when there is no such
 * section, and every status check calls it healthy. Only a page that works is read, and anything
 * that stops it being read is `Unverifiable`: a missing section is reported only from HTML that was
 * actually searched.
 */
final readonly class AnchorChecker
{
    /**
     * @param  ExternalProber  $prober  The scan's prober, which already knows each address's answer.
     * @param  InternalResolver  $resolver  Finds the address of a page this install serves.
     * @param  PageRenderer  $renderer  Renders such a page.
     * @param  HostThrottle  $throttle  Paces the requests to other hosts.
     */
    public function __construct(
        private ExternalProber $prober,
        private InternalResolver $resolver,
        private PageRenderer $renderer,
        private HostThrottle $throttle,
    ) {}

    /**
     * Whether a link names a section of a page that can be looked for.
     *
     * @param  LinkOccurrence  $occurrence  The link.
     * @return bool True for a link to a page, with a fragment that is not a special one.
     */
    public static function applies(LinkOccurrence $occurrence): bool
    {
        return match ($occurrence->kind) {
            LinkKind::External, LinkKind::FirstPartyOther, LinkKind::Internal, LinkKind::EntryReference => self::fragmentOf($occurrence->value) !== null,
            default => false,
        };
    }

    /**
     * The section an address names, or null when it names none.
     *
     * `#` and `#top` lead to the top of any page, a `:~:text=` directive highlights words rather
     * than naming a section, and `link_health.anchors.special_fragments` lists the forms a page's
     * own scripts read.
     *
     * @param  string  $address  The address.
     * @return string|null The fragment as written, without its `#`.
     */
    public static function fragmentOf(string $address): ?string
    {
        if (! str_contains($address, '#')) {
            return null;
        }

        $fragment = Str::before(Str::after($address, '#'), ':~:');

        /** @var list<string> $special */
        $special = config('link_health.anchors.special_fragments', []);

        return $fragment === '' || Str::lower($fragment) === 'top' || Str::is($special, $fragment)
            ? null
            : $fragment;
    }

    /**
     * Look for the section a checked link names.
     *
     * @param  LinkOccurrence  $occurrence  The link.
     * @param  ProbeOutcome|ResolutionState  $outcome  What checking its address found.
     * @param  LinkTarget|null  $target  Where that check ended.
     * @return AnchorFinding|null What to report instead, or null when the link's own result stands.
     */
    public function check(LinkOccurrence $occurrence, ProbeOutcome|ResolutionState $outcome, ?LinkTarget $target): ?AnchorFinding
    {
        $redirected = $outcome === ProbeOutcome::Redirected;

        if ($outcome === ProbeOutcome::Healthy || $redirected) {
            $fragment = self::fragmentOf($target->finalUrl ?? $occurrence->value);
        } elseif ($outcome === ResolutionState::Ok && ! $target instanceof LinkTarget) {
            $fragment = self::fragmentOf($occurrence->value);
        } else {
            // The page fails, or an internal link is already reported to be repointed
            return null;
        }

        // A redirect can lead to a special fragment, or to another section than the link names
        if ($fragment === null) {
            return null;
        }

        $page = $outcome === ResolutionState::Ok ? $this->internalPage($occurrence) : $this->externalPage($occurrence->value);

        if ($page->problem !== null) {
            // A redirect to repoint is more use to an editor than a section that was not checked
            return $redirected ? null : new AnchorFinding(ProbeOutcome::Unverifiable, $page->problem);
        }

        return $page->has($fragment)
            ? null
            : new AnchorFinding(ProbeOutcome::MissingAnchor, sprintf('The page has no section named "%s"', $fragment));
    }

    /**
     * The anchors on a page another host serves.
     *
     * @param  string  $url  The link's address.
     * @return PageAnchors The anchors, or why the page was not read.
     */
    private function externalPage(string $url): PageAnchors
    {
        $this->throttle->reserve($url);

        return $this->prober->pageAnchors($url);
    }

    /**
     * The anchors on a page this install serves.
     *
     * @param  LinkOccurrence  $occurrence  The link.
     * @return PageAnchors The anchors, or why the page was not read.
     */
    private function internalPage(LinkOccurrence $occurrence): PageAnchors
    {
        $url = $this->resolver->pageUrl($occurrence);

        return $url === null
            ? PageAnchors::unread('The link has no page address of its own, so its section was not checked')
            : $this->renderer->anchors($url);
    }
}
