<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Statamic\Assets\Asset as AssetItem;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Term;
use Statamic\Filesystem\FlysystemAdapter;
use Statamic\Sites\Site as StatamicSite;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\Redirects\Support\RedirectPattern;
use UAMSWeb\Aether\Redirects\Support\RedirectRuleMatcher;
use UAMSWeb\Aether\Redirects\Support\RedirectSource;
use UAMSWeb\Aether\Redirects\Support\SitePath;

/**
 * Resolve every internal target in-process, without a single HTTP request (UAMS-Web/uams-statamic-archive#1765).
 *
 * A dangling reference is a broken link that can be PROVEN broken by looking it up, and the lookup
 * answers a strictly stronger question than fetching the URL would. A `404` cannot distinguish a
 * deleted entry from an unpublished one from a redirected path, and it cannot see a dangling
 * `entries` relation at all, because that has no URL to probe. Lookup also costs no network,
 * cannot be rate-limited, and works for content that is not publicly reachable.
 *
 * Resolution is SITE-AWARE. An occurrence is resolved in the context of its origin site, because
 * a path that resolves on one site may not exist on another, and an entry published on one site
 * may be unpublished on the next.
 *
 * Redirect awareness runs through {@see RedirectRuleMatcher}, which is the same selection
 * `UAMSWeb\Aether\Redirects\Tags\FindRedirectRule` serves from — extracted for this purpose in UAMS-Web/uams-statamic-archive#1765. Re-deriving it
 * here would let the report and the served behavior disagree, which is the one outcome the
 * acceptance criteria rule out.
 */
final class InternalResolver
{
    /**
     * Routable-URL keys per site, built once per site and reused.
     *
     * @var array<string, array<string, true>>
     */
    private array $routableKeys = [];

    /**
     * Site-relative path keys per site, built alongside {@see $routableKeys}.
     *
     * @var array<string, array<string, true>>
     */
    private array $siteRelativeKeys = [];

    /**
     * Redirect rules per site, read once per site and reused.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $redirectRules = [];

    /**
     * @param  RedirectRuleMatcher  $matcher  The shared redirect selection.
     */
    public function __construct(private readonly RedirectRuleMatcher $matcher) {}

    /**
     * Resolve one occurrence against the content repositories.
     *
     * @param  LinkOccurrence  $occurrence  The occurrence to resolve.
     * @return Resolution What became of its target.
     */
    public function resolve(LinkOccurrence $occurrence): Resolution
    {
        return match ($occurrence->kind) {
            LinkKind::EntryReference, LinkKind::EntryRelation => $this->resolveEntry($occurrence),
            LinkKind::AssetReference => $this->resolveAsset($occurrence),
            LinkKind::TermReference => $this->resolveTerm($occurrence),
            LinkKind::Internal => $this->resolveInternalUrl($occurrence),
            // External, FirstPartyOther, NonHttp and FragmentOnly are other slices' work, or have
            // no target to look up. Reported rather than dropped so a caller can tell an
            // unexamined occurrence from a healthy one.
            default => new Resolution(ResolutionState::NotChecked),
        };
    }

    /**
     * The absolute address of the page a link leads to, without its fragment (#176).
     *
     * A redirect rule's own address has none, because it is written relative to its site and is
     * not a link on a page. An entry that redirects has none either, because it serves no page.
     *
     * @param  LinkOccurrence  $occurrence  An internal URL or an entry reference.
     * @return string|null The address, or null when this install serves no page for it.
     */
    public function pageUrl(LinkOccurrence $occurrence): ?string
    {
        if ($occurrence->kind === LinkKind::EntryReference) {
            $id = $this->entryIdOf($occurrence);
            $entry = $id === null ? null : Entry::find($id);
            $served = $entry instanceof EntryItem ? $this->servedEntry($entry, $occurrence) : null;

            // An entry that redirects gives the address it redirects to, which can be on another host
            if (! $served instanceof EntryItem || $served->isRedirect()) {
                return null;
            }

            $url = $served->absoluteUrl();

            return \is_string($url) ? $url : null;
        }

        if ($this->isRedirectRulePath($occurrence)) {
            return null;
        }

        [$address, $servedBy] = $this->locate($occurrence->value, $occurrence->site);

        return $servedBy === null ? null : $this->originOf($servedBy).Str::before($address, '#');
    }

    /**
     * Resolve an `entry::` reference or a bare `entries`-relation id.
     *
     * `missing` and `unpublished` are separated deliberately: the first means the target is gone
     * and the link must be repointed, the second means the content is still there and the fix is
     * editorial. Collapsing them would make the report unactionable.
     */
    private function resolveEntry(LinkOccurrence $occurrence): Resolution
    {
        $id = $this->entryIdOf($occurrence);

        if ($id === null || $id === '') {
            return new Resolution(ResolutionState::Missing, $occurrence->value);
        }

        $entry = Entry::find($id);

        if (! $entry instanceof EntryItem) {
            return new Resolution(ResolutionState::Missing, $id);
        }

        $localized = $this->servedEntry($entry, $occurrence);

        if (! $localized instanceof EntryItem) {
            return new Resolution(ResolutionState::Missing, $id);
        }

        return $localized->published() === true
            ? new Resolution(ResolutionState::Ok)
            : new Resolution(ResolutionState::Unpublished, $id);
    }

    /**
     * The id an entry reference names, or null when it is not one.
     *
     * A link may carry a query or fragment after the id (`entry::<id>#section`), which the render
     * path keeps on the resolved URL (#582). Neither is part of the id, so looking the whole body
     * up would report a live entry as missing.
     */
    private function entryIdOf(LinkOccurrence $occurrence): ?string
    {
        $body = $this->referenceBody($occurrence->value, 'entry');

        return $body === null ? null : preg_replace('/[?#].*$/s', '', $body);
    }

    /**
     * The localization of an entry that a link in the occurrence's site leads to.
     *
     * It is the one for the occurrence's own site, which is what decides publication: an entry live
     * on the default site may be absent or unpublished on a sibling.
     *
     * Except for a relation whose field sets `select_across_sites`: Statamic serves such a relation
     * from the entry in its own site, without localizing it (`entriesInTheirSite()` in its `Entries`
     * fieldtype), so the entry as found is the one that is shown (#2256).
     */
    private function servedEntry(EntryItem $entry, LinkOccurrence $occurrence): ?EntryItem
    {
        if ($occurrence->site === '' || ($occurrence->kind === LinkKind::EntryRelation && $occurrence->selectsAcrossSites)) {
            return $entry;
        }

        /** @var EntryItem|null $localized */
        $localized = $entry->in($occurrence->site);

        return $localized;
    }

    /**
     * Resolve an `asset::` reference, confirming the FILE and not merely the reference.
     *
     * A well-formed reference whose container is gone is `missing`; one whose container resolves
     * but whose file is absent from disk is `missing_file`. The second is the case that a
     * shape-based check cannot see, and the reason this slice touches the filesystem at all.
     */
    private function resolveAsset(LinkOccurrence $occurrence): Resolution
    {
        $reference = $this->referenceBody($occurrence->value, 'asset');

        if ($reference === null) {
            return new Resolution(ResolutionState::Missing, $occurrence->value);
        }

        // `container::path` when the reference names one, otherwise the configured default.
        // The limit is unobservable: raising it only changes the split for a reference whose PATH
        // itself contains `::`, and the reference format uses that as its own separator, so such a
        // path cannot be represented unambiguously in the first place.
        // @pest-mutate-ignore: IncrementInteger
        [$containerHandle, $path] = str_contains($reference, '::')
            ? explode('::', $reference, 2)
            : [null, $reference];

        if ($containerHandle !== null && AssetContainer::find($containerHandle) === null) {
            return new Resolution(ResolutionState::Missing, $containerHandle);
        }

        $asset = Asset::find($reference);

        if (! $asset instanceof AssetItem) {
            return new Resolution(ResolutionState::Missing, $reference);
        }

        // `$asset->exists()` is NOT a disk check — measured: it returns true for an asset whose
        // file has been deleted, on a freshly fetched instance as well as a stale one, because it
        // consults the asset's own metadata. Trusting it would make `missing_file` unreachable,
        // which is the one state the criterion asks this method to establish. Ask the disk.
        /** @var \Statamic\Assets\AssetContainer $container */
        $container = $asset->container();
        /** @var FlysystemAdapter $disk */
        $disk = $container->disk();

        /** @var string $assetPath */
        $assetPath = $asset->path();

        return $disk->exists($assetPath) === true
            ? new Resolution(ResolutionState::Ok)
            : new Resolution(ResolutionState::MissingFile, $path);
    }

    /**
     * Resolve a `term::` reference through the taxonomy repositories.
     */
    private function resolveTerm(LinkOccurrence $occurrence): Resolution
    {
        $reference = $this->referenceBody($occurrence->value, 'term');

        if ($reference === null) {
            return new Resolution(ResolutionState::Missing, $occurrence->value);
        }

        $term = Term::find($reference);

        return $term instanceof LocalizedTerm
            ? new Resolution(ResolutionState::Ok)
            : new Resolution(ResolutionState::Missing, $reference);
    }

    /**
     * Resolve a root-relative or same-host URL against the routable index, then the redirects.
     *
     * Order matters: a path that resolves directly is `ok` and never consults the redirect rules,
     * which mirrors the front end — a live URL is served, not redirected.
     */
    private function resolveInternalUrl(LinkOccurrence $occurrence): Resolution
    {
        // A redirect rule's target can be a pattern filled in from the matched request, so no
        // entry or route carries it as a literal path (UAMS-Web/uams-statamic#2257).
        if ($this->isRedirectTargetPattern($occurrence)) {
            return new Resolution(ResolutionState::NotChecked);
        }

        $field = $this->redirectRuleField($occurrence);

        // A rule's source is one pattern, whose `?` may not begin a query, so it is matched whole.
        // Any other address is served by its path alone, with its query beside it (#172).
        [$path, $query] = $field === 'source'
            ? [$occurrence->value, '']
            : $this->splitAddress($this->withoutHost($occurrence->value));

        if ($path === '') {
            return new Resolution(ResolutionState::NotChecked);
        }

        $isRulePath = $this->isRedirectRulePath($occurrence);

        // A redirect rule's source and target are written relative to its site, and the redirects
        // add-on serves them that way (UAMS-Web/aether-redirects#328), so a rule path is compared
        // with each entry's site-relative `uri()`. A link written in content is served as written
        // from the host root, so it is compared with `url()`, which carries a site's path prefix
        // (UAMS-Web/uams-statamic#2391). The two agree on a site at the host root.
        $routable = $isRulePath ? $this->siteRelativeKeys($occurrence->site) : $this->routableUrlKeys($occurrence->site);

        if ($this->isServedDirectly($path, $query, $routable)) {
            return new Resolution(ResolutionState::Ok);
        }

        // A rule matches a request by its site-relative path, so a link written in content is moved
        // into its site before it is matched, and one outside the site matches no rule.
        $subject = $isRulePath ? $path : SitePath::relative($path, $this->siteUrl($occurrence->site));

        if ($subject === null) {
            return new Resolution(ResolutionState::Missing, $path);
        }

        $matched = $this->matcher->match($this->rulesFor($occurrence->site), $subject, $query);

        // A rule's own source is the address the rule answers, not a link to repoint (#172)
        if ($matched !== [] && $field === 'source') {
            return new Resolution(ResolutionState::Ok);
        }

        $destination = $this->destinationOf($matched[0] ?? [], $occurrence->site);

        if ($destination === null) {
            return new Resolution(ResolutionState::Missing, $path);
        }

        return $this->followRules($path, (string) strstr($occurrence->value, '#'), $destination, $occurrence->site);
    }

    /**
     * Follow a redirect through any further rules to the address a visitor ends at (#172).
     *
     * The chain ends at the first address that is served, leaves this install, or that no rule
     * redirects. The last of those is still reported as redirected: this resolver indexes entries
     * alone, so an address it does not know may be a term or an application route.
     *
     * Each hop is a request of its own, so it is answered by the site its address is on, and a
     * browser carries the link's `#section` along until a redirect names another.
     *
     * @param  string  $path  The path the link carries, for the report on a chain that never ends.
     * @param  string  $fragment  The link's own fragment with its `#`, or an empty string.
     * @param  string  $destination  Where the first rule sends it.
     * @param  string  $site  The occurrence's site handle.
     * @return Resolution The last destination and the hops to it, or a loop past
     *                    {@see ExternalProber::MAX_REDIRECTS}.
     */
    private function followRules(string $path, string $fragment, string $destination, string $site): Resolution
    {
        $origin = $this->originOf($site);

        foreach (range(1, ExternalProber::MAX_REDIRECTS) as $hops) {
            [$address, $servedBy] = $this->locate($destination, $site);
            $fragment = strstr($address, '#') ?: $fragment;
            $next = $servedBy === null ? null : $this->nextDestination($address, $servedBy);

            if ($servedBy === null || $next === null) {
                // An address on the link's own host is written the way rules are, without the host
                $host = $servedBy === null || $this->originOf($servedBy) === $origin ? '' : $this->originOf($servedBy);

                return new Resolution(ResolutionState::Redirected, $host.Str::before($address, '#').$fragment, $hops);
            }

            [$destination, $site] = [$next, $servedBy];
        }

        return new Resolution(ResolutionState::RedirectLoop, $path);
    }

    /**
     * The site that answers for a redirect's destination, and the destination on that site's host.
     *
     * @param  string  $destination  An address as a redirect names it.
     * @param  string  $site  The handle of the site that redirected to it.
     * @return array{0: string, 1: string|null} The address, and the site's handle. An address this
     *                                          install does not serve is unchanged, with no site.
     */
    private function locate(string $destination, string $site): array
    {
        $origin = $this->originOf($site);

        if (! str_starts_with($destination, '/') || str_starts_with($destination, '//')) {
            $host = parse_url($destination, PHP_URL_HOST);
            $origin = \is_string($host) ? $this->originServing($host) : null;

            if ($origin === null) {
                return [$destination, null];
            }

            $destination = Str::start($this->withoutHost($destination), '/');
        }

        // Statamic picks the site by the longest URL the request is under, and the default otherwise
        /** @var StatamicSite|null $servedBy */
        $servedBy = Site::findByUrl($origin.$this->splitAddress($destination)[0]);
        /** @var string $handle */
        $handle = ($servedBy ?? $this->defaultSite())->handle();

        return [$destination, $handle];
    }

    /**
     * Where a redirect's destination is itself redirected to, or null when it is where it ends.
     *
     * @param  string  $address  A root-relative address.
     * @param  string  $site  The handle of the site that serves it.
     * @return string|null The next address, or null when no further rule applies.
     */
    private function nextDestination(string $address, string $site): ?string
    {
        [$path, $query] = $this->splitAddress($address);

        if ($this->isServedDirectly($path, $query, $this->routableUrlKeys($site))) {
            return null;
        }

        $subject = SitePath::relative($path, $this->siteUrl($site));

        if ($subject === null) {
            return null;
        }

        $matched = $this->matcher->match($this->rulesFor($site), $subject, $query);

        return $this->destinationOf($matched[0] ?? [], $site);
    }

    /**
     * Whether an entry serves an address, so that no redirect rule is read for it.
     *
     * A WordPress permalink (`/?p=<id>`) is the exception: `RedirectWordPressQueryPermalinks`
     * answers it before the home page does.
     *
     * @param  string  $path  The path.
     * @param  string  $query  The query, without its `?`.
     * @param  array<string, true>  $routable  The paths entries serve, by collision key.
     */
    private function isServedDirectly(string $path, string $query, array $routable): bool
    {
        $key = RedirectSource::collisionKey($path);

        if ($key === '/' && preg_match('/^p=\d+$/', $query) === 1) {
            return false;
        }

        return isset($routable[$key]);
    }

    /**
     * The path and the query of a root-relative address, without its fragment.
     *
     * @param  string  $address  The address.
     * @return array{0: string, 1: string} The path, and the query without its `?`.
     */
    private function splitAddress(string $address): array
    {
        $address = Str::before($address, '#');

        return [Str::before($address, '?'), str_contains($address, '?') ? Str::after($address, '?') : ''];
    }

    /**
     * An address without its scheme and host. A root-relative one is unchanged.
     *
     * @param  string  $address  The address.
     * @return string The rest, which is empty for a bare host.
     */
    private function withoutHost(string $address): string
    {
        if (str_starts_with($address, '/') && ! str_starts_with($address, '//')) {
            return $address;
        }

        /** @var string $rest */
        $rest = preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//[^/?#]*~i', '', $address);

        return $rest;
    }

    /**
     * The scheme and host one site is served on, such as `https://www.uams.edu`.
     *
     * @param  string  $site  The site handle. An empty or unknown one reads as the default site.
     * @return string The origin, with no trailing slash.
     */
    private function originOf(string $site): string
    {
        /** @var StatamicSite|null $resolved */
        $resolved = Site::get($site);

        return $this->origin($resolved ?? $this->defaultSite());
    }

    /**
     * The origin of the site served on a host, whatever scheme an address names it with.
     *
     * @param  string  $host  The host.
     * @return string|null The origin, or null when no site is served there.
     */
    private function originServing(string $host): ?string
    {
        /** @var iterable<StatamicSite> $sites */
        $sites = Site::all();

        foreach ($sites as $site) {
            $origin = $this->origin($site);

            if (parse_url($origin, PHP_URL_HOST) === strtolower($host)) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * The scheme and host of a site's URL.
     *
     * @param  StatamicSite  $site  The site.
     * @return string The origin, in lower case.
     */
    private function origin(StatamicSite $site): string
    {
        /** @var string $url */
        $url = $site->absoluteUrl();

        return strtolower(substr($url, 0, -\strlen($this->withoutHost($url)) ?: null));
    }

    /**
     * The site Statamic falls back to for a request under no site's URL.
     */
    private function defaultSite(): StatamicSite
    {
        /** @var StatamicSite $default */
        $default = Site::default();

        return $default;
    }

    /**
     * Where a matched rule sends a visitor, or null when it does not redirect (#172).
     *
     * Follows `UAMSWeb\Aether\Redirects\Services\NotFoundRedirectResolver`, which answers the
     * request: a rule can answer with an error status instead, and one whose target is missing or
     * unpublished leaves the page not found.
     *
     * @param  array<string, mixed>  $rule  The matched rule, or an empty array.
     * @param  string  $site  The occurrence's site handle.
     * @return string|null The address as the site serves it, or null.
     */
    private function destinationOf(array $rule, string $site): ?string
    {
        $response = $rule['response'] ?? null;

        // Bare ``in_array`` (not ``\in_array``): both sides are ints, so the strict flag decides
        // nothing, and Pest's TrueToFalse mutator skips it on a call written this way.
        if (is_numeric($response) && in_array((int) $response, [403, 404, 410, 451], true)) {
            return null;
        }

        $target = match ($rule['target_type'] ?? null) {
            'entry' => $this->entryDestination($rule['target_entry'] ?? null, $site),
            'url' => $this->urlDestination($rule['target_url'] ?? null, $site),
            default => null,
        };

        if ($target === null) {
            return null;
        }

        $query = $rule['target_query_string'] ?? null;

        if (! \is_string($query) || $query === '') {
            return $target;
        }

        return $target.(str_contains($target, '?') ? '&' : '?').$query;
    }

    /**
     * A rule's stored address, moved into the site when it is a path: a rule is written relative to
     * its site, and is served from the host root.
     *
     * @param  mixed  $stored  The stored `target_url`.
     * @param  string  $site  The occurrence's site handle.
     * @return string|null The address, or null when the rule stores none.
     */
    private function urlDestination(mixed $stored, string $site): ?string
    {
        if (! \is_string($stored) || $stored === '') {
            return null;
        }

        // Laravel redirects to a target that is no address of its own, such as `new-page`, from
        // the host root
        return str_starts_with($stored, '/') || URL::isValidUrl($stored)
            ? SitePath::target($stored, $this->siteUrl($site))
            : '/'.$stored;
    }

    /**
     * The URL of the entry a rule targets, as it is localized on one site.
     *
     * @param  mixed  $stored  The stored `target_entry`: an id, or a list holding one.
     * @param  string  $site  The occurrence's site handle.
     * @return string|null The URL, or null for an entry that is gone, unpublished or has no route.
     */
    private function entryDestination(mixed $stored, string $site): ?string
    {
        $id = \is_array($stored) ? ($stored[0] ?? null) : $stored;
        $entry = \is_string($id) ? Entry::find($id) : null;

        if (! $entry instanceof EntryItem || $entry->published() !== true) {
            return null;
        }

        $localized = $entry->in($site);
        $served = $localized instanceof EntryItem ? $localized : $entry;

        // The rule sends a visitor to the localization, published or not, so an unpublished one
        // is a page that is not there
        if ($served->published() !== true) {
            return null;
        }

        $url = $served->url();

        return \is_string($url) ? $url : null;
    }

    /**
     * Whether an occurrence is a redirect rule's target written as a pattern.
     *
     * The rule matcher passes a regex rule's target to `preg_replace()` as its replacement, so
     * `$1`, `${1}` and `\1` are each filled in from the matched source; and a target ending in `*`
     * takes the rest of the request path. Either way the stored value is not a path anything is
     * served at, so resolving it literally would always report it missing. A target with neither
     * is a fixed path and is resolved like any other link.
     *
     * @param  LinkOccurrence  $occurrence  The occurrence being resolved.
     * @return bool True for a `target_url` in the `redirects` global that carries a capture
     *              reference or ends in the wildcard.
     */
    private function isRedirectTargetPattern(LinkOccurrence $occurrence): bool
    {
        if ($this->redirectRuleField($occurrence) !== 'target_url') {
            return false;
        }

        return RedirectPattern::isWildcard($occurrence->value)
            || preg_match('/\$\d|\$\{\d+\}|\\\\\d/', $occurrence->value) === 1;
    }

    /**
     * Whether an occurrence is a redirect rule's `source` or `target_url`.
     *
     * @param  LinkOccurrence  $occurrence  The occurrence being resolved.
     * @return bool True for either field of a rule in the `redirects` global.
     */
    private function isRedirectRulePath(LinkOccurrence $occurrence): bool
    {
        $field = $this->redirectRuleField($occurrence);

        return $field === 'source' || $field === 'target_url';
    }

    /**
     * The field an occurrence was read from when it is in the `redirects` global, or null.
     *
     * @param  LinkOccurrence  $occurrence  The occurrence being resolved.
     * @return string|int|null The last path segment, or null outside the `redirects` global.
     */
    private function redirectRuleField(LinkOccurrence $occurrence): string|int|null
    {
        if ($occurrence->itemType !== ContentItemType::Global
            || $occurrence->container !== 'redirects'
            || $occurrence->path === []) {
            return null;
        }

        return $occurrence->path[array_key_last($occurrence->path)];
    }

    /**
     * The body of a `statamic://kind::body` or bare `kind::body` reference, or null.
     *
     * @param  string  $value  The stored value.
     * @param  string  $kind  The reference kind — `entry`, `asset` or `term`.
     */
    private function referenceBody(string $value, string $kind): ?string
    {
        $bare = str_starts_with($value, 'statamic://')
            ? substr($value, \strlen('statamic://'))
            : $value;

        // A bare `entries`-relation id carries no prefix at all, and is the whole reference.
        // Equivalent without the empty-string test: an empty body reaches resolveEntry()'s
        // empty-id check and is reported Missing with the same empty value either way.
        if (! str_starts_with($bare, $kind.'::')) {
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            return $kind === 'entry' && $bare !== '' ? $bare : null;
        }

        // `strlen($kind.'::')` and the mutant's `strlen('::'.$kind)` are the same number —
        // measured, 7 for every kind here — so the concatenation order cannot be observed.
        // @pest-mutate-ignore: ConcatSwitchSides
        $body = substr($bare, \strlen($kind.'::'));

        return $body === '' ? null : $body;
    }

    /**
     * Every routable entry URL on one site, keyed the way stored sources are keyed.
     *
     * Uses `RedirectSource::collisionKey()` so this index and the redirect rules agree on what
     * counts as the same path — otherwise `/foo` and `/foo/` would resolve differently here than
     * they do when served.
     *
     * @return array<string, true>
     */
    private function routableUrlKeys(string $site): array
    {
        if (isset($this->routableKeys[$site])) {
            return $this->routableKeys[$site];
        }

        $keys = [];
        $siteRelative = [];

        /** @var iterable<mixed> $handles */
        $handles = CollectionFacade::handles();

        foreach ($handles as $handle) {
            if (! \is_string($handle)) {
                continue;
            }

            /** @var EntryQueryBuilder $query */
            $query = Entry::query();
            /** @var EntryQueryBuilder $query */
            $query = $query->where('collection', $handle);

            if ($site !== '') {
                /** @var EntryQueryBuilder $query */
                $query = $query->where('site', $site);
            }

            /** @var Collection<int, mixed> $entries */
            $entries = $query->get();

            foreach ($entries as $entry) {
                // Split rather than combined, because `ChangeOrIfContinueToMultiContinueRector`
                // requires it — and the split is load-bearing for a second reason. The annotation
                // below is per line AND per mutator, so it has to travel with the `instanceof`
                // half; left on a combined condition, or moved to the `published()` half, it
                // silences the wrong mutator on the wrong node and the survivor returns.
                //
                // Narrowing larastan requires at level 10: the query returns a loosely typed
                // collection, and the methods below are unresolvable without it. The facade cannot
                // yield a non-entry here, so the false branch is unreachable — the same class
                // recorded in LinkExtractor's docblock.
                // @pest-mutate-ignore: InstanceOfToTrue
                if (! $entry instanceof EntryItem) {
                    continue;
                }

                // Deliberately NOT exempt: an unpublished entry is a real, reachable skip, and the
                // routeless-collection case kills the mutant on it.
                if ($entry->published() !== true) {
                    continue;
                }

                $url = $entry->url();

                // The second guard is unreachable: an entry's `url()` returns a routable URL or
                // null, never the empty string, so `is_string()` has already short-circuited by
                // the time an empty value could matter. Covered from the null side by the
                // routeless-collection case.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                if (\is_string($url) && $url !== '') {
                    // The VALUE is never read — membership is tested with `isset()`, which is
                    // true for `false` as well as for `true`. Measured. Only a null would change
                    // the answer, and that is not what this mutator writes.
                    // @pest-mutate-ignore: TrueToFalse
                    $keys[RedirectSource::collisionKey($url)] = true;
                }

                $uri = $entry->uri();

                // `uri()` is null exactly when `url()` is: an entry in a collection with no route.
                if (\is_string($uri)) {
                    // The same reason as the TrueToFalse note above: only membership is read.
                    // @pest-mutate-ignore: TrueToFalse
                    $siteRelative[RedirectSource::collisionKey($uri)] = true;
                }
            }
        }

        $this->siteRelativeKeys[$site] = $siteRelative;

        return $this->routableKeys[$site] = $keys;
    }

    /**
     * Every routable entry path on one site relative to the site's own URL, keyed like
     * {@see routableUrlKeys()}.
     *
     * The two differ only on a site whose URL carries a path prefix, where `url()` includes the
     * prefix and `uri()` does not.
     *
     * @return array<string, true>
     */
    private function siteRelativeKeys(string $site): array
    {
        $this->routableUrlKeys($site);

        return $this->siteRelativeKeys[$site];
    }

    /**
     * The URL of one site, or of the default site for an occurrence with no site.
     *
     * @param  string  $site  The site handle, or an empty string.
     * @return string The site's URL, or an empty string when no site is found (read as the host root).
     */
    private function siteUrl(string $site): string
    {
        /** @var StatamicSite|null $resolved */
        $resolved = $site === '' ? Site::default() : Site::get($site);

        $url = $resolved?->url();

        return \is_string($url) ? $url : '';
    }

    /**
     * The redirect rules that apply on one site, read through the shared matcher.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rulesFor(string $site): array
    {
        if (isset($this->redirectRules[$site])) {
            return $this->redirectRules[$site];
        }

        $global = GlobalSet::findByHandle('redirects');

        if ($global === null) {
            return $this->redirectRules[$site] = [];
        }

        /** @var StatamicSite|null $defaultSite */
        $defaultSite = Site::default();
        /** @var string|null $defaultSiteHandle */
        // The null-safe operator cannot be observed: `Site::default()` returns a site in every
        // configured install, and an install with no default site cannot be constructed to test
        // against. The operator stays because the facade's signature admits null.
        // @pest-mutate-ignore: RemoveNullSafeOperator
        $defaultSiteHandle = $defaultSite?->handle();

        return $this->redirectRules[$site] = $this->matcher->rulesForSite(
            $global,
            // Two mutants land here and neither is observable. The cast is a no-op because the
            // handle is already a string wherever a default site exists (see the note above), and
            // changing the `''` comparison only routes an empty site through `rulesForSite` with
            // an empty handle — which merges the default site's list beneath it and arrives at the
            // same rules. The TERNARY itself is not exempt and is killed by the per-site case.
            // @pest-mutate-ignore: RemoveStringCast,EmptyStringToNotEmpty
            $site === '' ? (string) $defaultSiteHandle : $site,
            $defaultSiteHandle,
        );
    }
}
