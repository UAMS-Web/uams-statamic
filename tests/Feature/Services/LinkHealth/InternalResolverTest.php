<?php

declare(strict_types=1);

use App\Services\LinkHealth\ContentItemType;
use App\Services\LinkHealth\InternalResolver;
use App\Services\LinkHealth\LinkKind;
use App\Services\LinkHealth\LinkOccurrence;
use App\Services\LinkHealth\ResolutionState;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Statamic\Entries\Collection;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Globals\Variables;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Tags\Context;
use Statamic\Tags\Parameters;
use Statamic\Taxonomies\LocalizedTerm;
use Tests\Support\StacheIsolatedTestCase;
use Tests\Support\ThrowawayRoot;
use UAMSWeb\Aether\Redirects\Support\RedirectRuleMatcher;
use UAMSWeb\Aether\Redirects\Tags\FindRedirectRule;

/**
 * Coverage for {@see InternalResolver} — resolving internal targets by lookup rather than by
 * fetching them (UAMS-Web/uams-statamic-archive#1765).
 *
 * The distinctions under test are the point of the slice. An HTTP probe collapses `missing`,
 * `unpublished` and `redirected` into one `404`, and cannot see a dangling `entries` relation at
 * all. Every case here is decided from the content repositories, so the file runs with the
 * network unavailable.
 *
 * @command  php artisan test --compact tests/Feature/Services/LinkHealth/InternalResolverTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(InternalResolver::class);

const IR_COLLECTION = 'ir_pages';
const IR_TAXONOMY = 'ir_topics';

function irResolver(): InternalResolver
{
    return new InternalResolver(new RedirectRuleMatcher);
}

/**
 * An occurrence carrying one value of one kind, originating on one site.
 */
function irOccurrence(string $value, LinkKind $kind, string $site = 'default', bool $selectsAcrossSites = false): LinkOccurrence
{
    return new LinkOccurrence(
        ContentItemType::Entry,
        IR_COLLECTION,
        'ir-origin',
        $site,
        'body',
        [],
        $value,
        $kind,
        $selectsAcrossSites,
    );
}

function irMakeEntry(string $id, string $slug, bool $published, string $site = 'default'): void
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->collection(IR_COLLECTION);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->id($id);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->slug($slug);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->published($published);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->locale($site);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->data(['title' => $slug]);
    $entry->saveQuietly();
}

beforeEach(function (): void {
    /** @var Collection $collection */
    $collection = CollectionFacade::make(IR_COLLECTION);
    /** @var Collection $collection */
    $collection = $collection->title('IR Pages');
    /** @var Collection $collection */
    $collection = $collection->routes('/ir/{slug}');
    $collection->save();

    /** @var Statamic\Taxonomies\Taxonomy $taxonomy */
    $taxonomy = Taxonomy::make(IR_TAXONOMY);
    /** @var Statamic\Taxonomies\Taxonomy $taxonomy */
    $taxonomy = $taxonomy->title('IR Topics');
    $taxonomy->save();
});

// --- entry references and relations ----------------------------------------
//
// AC1. `missing` and `unpublished` are different editorial problems: the first needs the link
// repointed, the second needs the content published. A 404 cannot tell them apart, which is the
// whole reason this slice looks the target up instead of fetching it.

it('resolves a live entry reference as ok', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('entry::ir-live', LinkKind::EntryReference))->state)
        ->toBe(ResolutionState::Ok);
});

it('resolves a deleted entry reference as missing, naming the id', function (): void {
    $resolution = irResolver()->resolve(irOccurrence('entry::ir-gone', LinkKind::EntryReference));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('ir-gone')
        ->and($resolution->isBroken())->toBeTrue();
});

it('separates an unpublished entry from a missing one', function (): void {
    irMakeEntry('ir-draft', 'draft', false);

    $resolution = irResolver()->resolve(irOccurrence('entry::ir-draft', LinkKind::EntryReference));

    expect($resolution->state)->toBe(ResolutionState::Unpublished)
        ->and($resolution->state)->not->toBe(ResolutionState::Missing)
        ->and($resolution->isBroken())->toBeTrue();
});

it('resolves the statamic:// scheme the same as a bare reference', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('statamic://entry::ir-live', LinkKind::EntryReference))->state)
        ->toBe(ResolutionState::Ok);
});

// A reference whose body is only a query or fragment carries no id at all. It is reported as
// missing naming the whole reference, so the report says which link to repoint: looking up the
// empty id instead would name nothing.
it('reports a fragment-only or query-only entry reference as missing, naming the reference', function (string $value): void {
    $resolution = irResolver()->resolve(irOccurrence($value, LinkKind::EntryReference));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe($value);
})->with([
    'fragment only' => ['entry::#section'],
    'query only' => ['entry::?x=1'],
    'fragment only, statamic:// scheme' => ['statamic://entry::#section'],
]);

// A bare id from an `entries` fieldtype has no URL to probe, so an HTTP check cannot see it at
// all. This is the case the ticket names as only reachable by lookup.
it('resolves a bare entries-relation id, which has no URL to probe', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('ir-live', LinkKind::EntryRelation))->state)
        ->toBe(ResolutionState::Ok);

    expect(irResolver()->resolve(irOccurrence('ir-nope', LinkKind::EntryRelation))->state)
        ->toBe(ResolutionState::Missing);
});

// A relation field that sets `select_across_sites` is served from the related entry in its own
// site: Statamic's `Entries` fieldtype does not localize it to the referencing entry's site
// (`entriesInTheirSite()`). In the second pilot import 30,457 occurrences were reported missing
// because the resolver localized them anyway (#2256).
it('resolves a relation to an entry on another site through a field that selects across sites', function (): void {
    irMakeEntry('ir-health-live', 'health-live', true, 'health');
    irMakeEntry('ir-health-draft', 'health-draft', false, 'health');

    expect(irResolver()->resolve(irOccurrence('ir-health-live', LinkKind::EntryRelation, 'default', true))->state)
        ->toBe(ResolutionState::Ok);

    // Publication is still read, from the entry in its own site.
    expect(irResolver()->resolve(irOccurrence('ir-health-draft', LinkKind::EntryRelation, 'default', true))->state)
        ->toBe(ResolutionState::Unpublished);
});

it('keeps a relation to an entry on another site missing through a field that does not select across sites', function (): void {
    irMakeEntry('ir-health-live', 'health-live', true, 'health');

    $resolution = irResolver()->resolve(irOccurrence('ir-health-live', LinkKind::EntryRelation, 'default'));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('ir-health-live');
});

it('reports an id that exists on no site as missing through either kind of relation field', function (bool $selectsAcrossSites): void {
    $resolution = irResolver()->resolve(irOccurrence('ir-nowhere', LinkKind::EntryRelation, 'default', $selectsAcrossSites));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('ir-nowhere');
})->with([
    'selects across sites' => [true],
    'does not' => [false],
]);

// The setting belongs to `entries` relation fields. An `entry::` reference in a link or markup is
// served at the referencing site's URL, so it is still localized whatever the flag says.
it('still localizes an entry reference that carries the across-sites flag', function (): void {
    irMakeEntry('ir-health-live', 'health-live', true, 'health');

    expect(irResolver()->resolve(irOccurrence('entry::ir-health-live', LinkKind::EntryReference, 'default', true))->state)
        ->toBe(ResolutionState::Missing);
});

// --- term references --------------------------------------------------------

it('resolves a live term reference as ok and a dangling one as missing', function (): void {
    /** @var Statamic\Taxonomies\Term $term */
    $term = Term::make();
    /** @var Statamic\Taxonomies\Term $term */
    $term = $term->taxonomy(IR_TAXONOMY);
    /** @var LocalizedTerm $term */
    $term = $term->inDefaultLocale();
    /** @var LocalizedTerm $term */
    $term = $term->slug('ir-topic');
    $term->data(['title' => 'IR Topic']);
    $term->saveQuietly();

    expect(irResolver()->resolve(irOccurrence('term::'.IR_TAXONOMY.'::ir-topic', LinkKind::TermReference))->state)
        ->toBe(ResolutionState::Ok);

    expect(irResolver()->resolve(irOccurrence('term::'.IR_TAXONOMY.'::nope', LinkKind::TermReference))->state)
        ->toBe(ResolutionState::Missing);
});

// --- kinds this slice does not own -----------------------------------------
//
// Reported as NotChecked rather than dropped: a caller must be able to tell "not examined" from
// "examined and healthy", and an omitted row cannot express that.
it('reports kinds outside this slice as not checked, rather than omitting them', function (LinkKind $kind): void {
    expect(irResolver()->resolve(irOccurrence('https://example.com/x', $kind))->state)
        ->toBe(ResolutionState::NotChecked);
})->with([
    'external' => [LinkKind::External],
    'first-party elsewhere' => [LinkKind::FirstPartyOther],
    'non-http' => [LinkKind::NonHttp],
    'fragment only' => [LinkKind::FragmentOnly],
]);

it('never reports an unchecked or redirected occurrence as broken', function (): void {
    // `Redirected` resolves today; recommending a new target is #172's job.
    expect(irResolver()->resolve(irOccurrence('mailto:x@y.z', LinkKind::NonHttp))->isBroken())
        ->toBeFalse();
});

// --- root-relative URLs -----------------------------------------------------
//
// AC3. Resolved against the routable index rather than fetched, keyed through
// `RedirectSource::collisionKey()` so this and the redirect rules agree on what counts as the
// same path — otherwise `/foo` and `/foo/` would resolve differently here than when served.

it('resolves a root-relative URL that matches a routable entry', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('/ir/live', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Ok);
});

it('resolves a root-relative URL that matches nothing as missing', function (): void {
    irMakeEntry('ir-live', 'live', true);

    $resolution = irResolver()->resolve(irOccurrence('/ir/never-existed', LinkKind::Internal));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('/ir/never-existed');
});

// An unpublished entry is not routable, so a URL pointing at one is not `ok`. This is the URL-side
// counterpart of the reference-side distinction above.
it('does not treat an unpublished entry as a routable URL', function (): void {
    irMakeEntry('ir-draft', 'draft', false);

    expect(irResolver()->resolve(irOccurrence('/ir/draft', LinkKind::Internal))->state)
        ->not->toBe(ResolutionState::Ok);
});

it('agrees on trailing-slash variants, because both sides use the same normalization', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('/ir/live/', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Ok);
});

it('resolves the path component of an absolute same-host URL', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('https://www.uams.edu/ir/live', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Ok);
});

// --- redirect awareness -----------------------------------------------------
//
// AC4. A path served by a redirect rule is not broken. The rules are selected through the same
// `RedirectRuleMatcher` the `find_redirect_rule` tag serves from, extracted in UAMS-Web/uams-statamic-archive#1765 for exactly
// this reason — re-deriving the selection here would let the report and the served behavior
// disagree, which is the outcome the criterion rules out.

/**
 * Persist a `redirects` global carrying the given rules.
 *
 * @param  list<array<string, mixed>>  $rules  Rules on the default site.
 * @param  list<array<string, mixed>>  $siteRules  Rules belonging to the non-default site.
 */
function irMakeRedirects(array $rules, array $siteRules = []): void
{
    // Shaped like production: the `redirects` field is non-localizable and the global is
    // registered on both sites with null origins, so there is no cascade and a per-site read
    // returns only that site's own list. Without this the per-site write below does not persist,
    // and a test asserting per-site behavior would pass for the wrong reason.
    $blueprint = Blueprint::makeFromFields([
        'redirects' => ['type' => 'replicator', 'localizable' => false],
    ]);
    $blueprint->setHandle('redirects');
    $blueprint->setNamespace('globals');
    $blueprint->save();

    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::make('redirects');
    $set->title('Redirects');
    $set->sites(['default' => null, 'health' => null]);
    $set->save();

    foreach (['default' => $rules, 'health' => $siteRules] as $site => $list) {
        /** @var Variables $localization */
        $localization = $set->makeLocalization($site);
        /** @var Variables $localization */
        $localization = $localization->data(['redirects' => $list]);
        $localization->save();
    }
}

it('resolves a path served only by a redirect rule as redirected, not missing', function (): void {
    irMakeRedirects([
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => true, 'order' => 10],
    ]);

    $resolution = irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal));

    expect($resolution->state)->toBe(ResolutionState::Redirected)
        ->and($resolution->detail)->toBe('/ir/live')
        // It works today, so it is not something to hand an editor as broken.
        ->and($resolution->isBroken())->toBeFalse();
});

// The filters are the tag's, not a re-derivation. A disabled rule does not serve the path, so the
// resolver must not report it as redirected either.
it('does not treat a disabled rule as serving the path', function (): void {
    irMakeRedirects([
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => false, 'order' => 10],
    ]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Missing);
});

// A live path is served directly and never consults the rules, which mirrors the front end.
it('prefers a routable URL over a redirect rule that also covers it', function (): void {
    irMakeEntry('ir-live', 'live', true);
    irMakeRedirects([
        ['source' => '/ir/live', 'target_type' => 'url', 'target_url' => '/ir/elsewhere', 'enabled' => true, 'order' => 10],
    ]);

    expect(irResolver()->resolve(irOccurrence('/ir/live', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Ok);
});

// The criterion states agreement with what the TAG serves, so this asserts it directly rather
// than asserting each side against a fixture and trusting they meet. Both go through the same
// `RedirectRuleMatcher`, so this is a check that the seam is actually shared — it would fail if a
// future edit re-derived either side.
it('agrees with what find_redirect_rule serves for the same path', function (string $path): void {
    irMakeEntry('ir-live', 'live', true);
    irMakeRedirects([
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => true, 'order' => 10],
        ['source' => '/ir/disabled', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => false, 'order' => 20],
    ]);

    $context = Mockery::mock(Context::class);
    $context->shouldReceive('get')->andReturnUsing(fn (string $key) => $key === 'current_uri' ? $path : null);
    $parameters = Mockery::mock(Parameters::class);
    $parameters->shouldReceive('get')->andReturnUsing(fn (string $key, mixed $default = null) => $default);

    $tag = new FindRedirectRule;
    $reflection = new ReflectionClass($tag);
    $reflection->getProperty('context')->setValue($tag, $context);
    $reflection->getProperty('params')->setValue($tag, $parameters);

    $tagRedirects = $tag->index() !== [];
    $resolverRedirects = irResolver()->resolve(irOccurrence($path, LinkKind::Internal))->state
        === ResolutionState::Redirected;

    expect($resolverRedirects)->toBe($tagRedirects);
})->with([
    'a path a rule serves' => ['/ir/old-path'],
    'a path only a DISABLED rule covers' => ['/ir/disabled'],
    'a path no rule mentions' => ['/ir/unmentioned'],
    'a live path, which is served rather than redirected' => ['/ir/live'],
]);

// --- asset references -------------------------------------------------------
//
// AC2. The file is confirmed on disk rather than the reference trusted. A well-formed reference
// whose file is gone is exactly what a shape-based check cannot see, and it is the reason this
// slice touches the filesystem at all.

const IR_DISK = 'ir_assets';
const IR_CONTAINER = 'ir_files';

function irMakeContainer(): void
{
    config(['filesystems.disks.'.IR_DISK => [
        'driver' => 'local',
        'root' => storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment()),
        'url' => '/ir-assets',
        'visibility' => 'public',
    ]]);

    File::ensureDirectoryExists(storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment()));

    /** @var Statamic\Assets\AssetContainer $container */
    $container = AssetContainer::make(IR_CONTAINER);
    $container->disk(IR_DISK);
    $container->title('IR Files');
    $container->save();
}

it('resolves an asset whose file is on disk as ok', function (): void {
    irMakeContainer();
    File::put(storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment().'/present.pdf'), '%PDF-1.4 probe');

    /** @var Statamic\Assets\AssetContainer $container */
    $container = AssetContainer::find(IR_CONTAINER);
    $container->makeAsset('present.pdf')->save();

    expect(irResolver()->resolve(irOccurrence('asset::'.IR_CONTAINER.'::present.pdf', LinkKind::AssetReference))->state)
        ->toBe(ResolutionState::Ok);
});

// The distinction the criterion names: the reference is well-formed and the container resolves,
// but the file is not there. `missing` would send an editor looking for a broken reference; the
// reference is fine and the FILE is what is gone.
it('separates a missing file from a missing reference', function (): void {
    irMakeContainer();
    File::put(storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment().'/vanishing.pdf'), '%PDF-1.4 probe');

    /** @var Statamic\Assets\AssetContainer $container */
    $container = AssetContainer::find(IR_CONTAINER);
    $container->makeAsset('vanishing.pdf')->save();

    // The asset record survives; the file underneath it does not.
    File::delete(storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment().'/vanishing.pdf'));

    $resolution = irResolver()->resolve(
        irOccurrence('asset::'.IR_CONTAINER.'::vanishing.pdf', LinkKind::AssetReference)
    );

    expect($resolution->state)->toBe(ResolutionState::MissingFile)
        ->and($resolution->state)->not->toBe(ResolutionState::Missing)
        ->and($resolution->isBroken())->toBeTrue();
});

it('resolves an asset whose container is gone as missing, naming the container', function (): void {
    irMakeContainer();

    $resolution = irResolver()->resolve(
        irOccurrence('asset::ir_no_such_container::x.pdf', LinkKind::AssetReference)
    );

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('ir_no_such_container');
});

// --- site awareness ---------------------------------------------------------
//
// AC5. An occurrence is resolved in the context of its ORIGIN site. A path that resolves on one
// site may not exist on another, and an entry live on one may be absent from the next — so the
// same stored value is legitimately healthy in one place and broken in another. A resolver that
// ignored the origin would report one of those two wrongly, every time.

it('resolves the same path differently depending on the occurrence origin site', function (): void {
    irMakeEntry('ir-live', 'live', true);

    // The entry exists only on the default site, so its URL is routable there and nowhere else.
    expect(irResolver()->resolve(irOccurrence('/ir/live', LinkKind::Internal, 'default'))->state)
        ->toBe(ResolutionState::Ok);

    expect(irResolver()->resolve(irOccurrence('/ir/live', LinkKind::Internal, 'health'))->state)
        ->toBe(ResolutionState::Missing);
});

it('resolves the same entry reference differently depending on the origin site', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('entry::ir-live', LinkKind::EntryReference, 'default'))->state)
        ->toBe(ResolutionState::Ok);

    // No localization on that site: the reference is not resolvable from there.
    expect(irResolver()->resolve(irOccurrence('entry::ir-live', LinkKind::EntryReference, 'health'))->state)
        ->toBe(ResolutionState::Missing);
});

// The per-site caches must not leak between sites — a single resolver instance answering for two
// origins is the normal case when walking a whole inventory.
it('keeps its per-site indexes separate within one resolver instance', function (): void {
    irMakeEntry('ir-live', 'live', true);
    $resolver = irResolver();

    // Warm the non-default site FIRST, so a leaking cache would make the default answer wrong.
    expect($resolver->resolve(irOccurrence('/ir/live', LinkKind::Internal, 'health'))->state)
        ->toBe(ResolutionState::Missing);
    expect($resolver->resolve(irOccurrence('/ir/live', LinkKind::Internal, 'default'))->state)
        ->toBe(ResolutionState::Ok);
});

// --- shapes the walk produces that the happy path does not ------------------
//
// An occurrence carries whatever the extractor found, and `LinkExtractor` writes an empty site
// when an item's locale is not a string. These cases exist because the resolver has branches for
// that and for a container-less asset reference, and neither was reachable from the tests above.

it('falls back to the default site when the occurrence carries no site', function (): void {
    irMakeEntry('ir-live', 'live', true);

    // Empty site: the entry is used as-is rather than localized, and the routable index is built
    // without a site filter.
    expect(irResolver()->resolve(irOccurrence('entry::ir-live', LinkKind::EntryReference, ''))->state)
        ->toBe(ResolutionState::Ok);

    expect(irResolver()->resolve(irOccurrence('/ir/live', LinkKind::Internal, ''))->state)
        ->toBe(ResolutionState::Ok);
});

it('reads redirect rules for the default site when the occurrence carries no site', function (): void {
    irMakeRedirects([
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => true, 'order' => 10],
    ]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal, ''))->state)
        ->toBe(ResolutionState::Redirected);
});

it('resolves an asset reference that names no container', function (): void {
    irMakeContainer();
    File::put(storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment().'/loose.pdf'), '%PDF-1.4 probe');
    /** @var Statamic\Assets\AssetContainer $container */
    $container = AssetContainer::find(IR_CONTAINER);
    $container->makeAsset('loose.pdf')->save();

    // No `container::` segment. The reference is passed through whole rather than split, so a
    // resolver that always split it would look up the wrong thing.
    expect(irResolver()->resolve(irOccurrence('asset::loose.pdf', LinkKind::AssetReference))->state)
        ->not->toBe(ResolutionState::Ok);
});

// --- reference and path parsing --------------------------------------------

it('rejects a reference whose body is empty, reporting the value it could not parse', function (string $value, LinkKind $kind): void {
    $resolution = irResolver()->resolve(irOccurrence($value, $kind));

    // The DETAIL is asserted, not just the state. A malformed reference and a well-formed one
    // pointing at nothing both resolve `missing`, so the state alone cannot tell them apart —
    // and the detail is what an editor needs to know which of the two they are looking at.
    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe($value);
})->with([
    'empty asset body' => ['asset::', LinkKind::AssetReference],
    'empty term body' => ['term::', LinkKind::TermReference],
    'asset with no prefix at all' => ['just-a-string', LinkKind::AssetReference],
    'term with no prefix at all' => ['just-a-string', LinkKind::TermReference],
]);

it('treats an internal value carrying no path as nothing to check', function (): void {
    // A bare fragment or query reaches `Internal` only through an odd stored value; there is no
    // path to resolve, and reporting it missing would be a false positive.
    expect(irResolver()->resolve(irOccurrence('?a=b', LinkKind::Internal))->state)
        ->toBe(ResolutionState::NotChecked);
});

it('resolves a root-relative path and an absolute URL to the same outcome', function (): void {
    irMakeEntry('ir-live', 'live', true);

    // Pins the `/`-prefixed short circuit against the parse_url branch: both must agree.
    $relative = irResolver()->resolve(irOccurrence('/ir/live', LinkKind::Internal))->state;
    $absolute = irResolver()->resolve(irOccurrence('https://www.uams.edu/ir/live', LinkKind::Internal))->state;

    expect($relative)->toBe($absolute)->and($relative)->toBe(ResolutionState::Ok);
});

it('splits an asset reference on the FIRST separator only, so a path may contain one', function (): void {
    irMakeContainer();
    File::ensureDirectoryExists(storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment().'/sub'));
    File::put(storage_path('framework/testing/'.IR_DISK.'/'.ThrowawayRoot::segment().'/sub/deep.pdf'), '%PDF-1.4 probe');
    /** @var Statamic\Assets\AssetContainer $container */
    $container = AssetContainer::find(IR_CONTAINER);
    $container->makeAsset('sub/deep.pdf')->save();

    // `container::sub/deep.pdf` must keep the whole remainder as the path. A split that took more
    // than two pieces would drop everything after the second separator.
    expect(irResolver()->resolve(irOccurrence('asset::'.IR_CONTAINER.'::sub/deep.pdf', LinkKind::AssetReference))->state)
        ->toBe(ResolutionState::Ok);
});

it('keeps walking a collection past an unpublished entry', function (): void {
    // The index skips unpublished entries. Stopping at the first one instead of continuing would
    // silently drop every routable URL after it, which no single-entry fixture can detect.
    irMakeEntry('ir-aaa-draft', 'aaa-draft', false);
    irMakeEntry('ir-zzz-live', 'zzz-live', true);

    expect(irResolver()->resolve(irOccurrence('/ir/zzz-live', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Ok);
});

it('finds a live page whatever query or section the link adds to its path', function (string $link): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence($link, LinkKind::Internal))->state)
        ->toBe(ResolutionState::Ok);
})->with([
    'a query' => ['/ir/live?utm=x'],
    'a section' => ['/ir/live#hours'],
    'a section holding a question mark' => ['/ir/live#hours?'],
    'both, on an absolute URL' => ['https://www.uams.edu/ir/live?utm=x#hours'],
]);

// The reference prefix must match `kind::` and not merely `kind`, and the `statamic://` scheme is
// stripped BEFORE that test. Each case below reports `missing` either way — what separates a
// correct parse from a sloppy one is the DETAIL, which is why these assert it.
it('requires the full `kind::` prefix, not merely the kind', function (): void {
    // `asset-not-a-reference` starts with `asset` but is not an `asset::` reference. Matching on the kind alone
    // would strip seven characters off an unrelated string and look up the remainder.
    $resolution = irResolver()->resolve(irOccurrence('asset-not-a-reference', LinkKind::AssetReference));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('asset-not-a-reference');
});

it('reports the whole stored value when a prefixed reference does not parse', function (): void {
    // The scheme is stripped first, so a sloppy parse would report the stripped remainder and an
    // editor would search for a value that is not what is stored.
    $resolution = irResolver()->resolve(irOccurrence('statamic://just-a-string', LinkKind::AssetReference));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('statamic://just-a-string');
});

it('rejects a bare scheme with nothing after it', function (): void {
    // `statamic://` strips to the empty string. An entry relation accepts a bare id, so the
    // emptiness check is the only thing standing between this and a lookup of ''.
    $resolution = irResolver()->resolve(irOccurrence('statamic://', LinkKind::EntryReference));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('statamic://');
});

// The rules are read for the OCCURRENCE's site, not for the default one. A resolver that always
// read the default site's list would miss a per-site rule entirely — and per-site rules are how
// the people-merge writes land, so this is a real shape rather than a contrived one.
it('reads a per-site redirect rule for the occurrence origin site', function (): void {
    irMakeRedirects(
        [['source' => '/ir/default-only', 'target_type' => 'url', 'target_url' => '/ir/a', 'enabled' => true, 'order' => 10]],
        [['source' => '/ir/health-only', 'target_type' => 'url', 'target_url' => '/ir/b', 'enabled' => true, 'order' => 10]],
    );

    // The per-site rule serves its own site. A link in content is written from the host root, so
    // on the `health` site it carries the site's `/health` prefix (UAMS-Web/aether-redirects#328).
    expect(irResolver()->resolve(irOccurrence('/health/ir/health-only', LinkKind::Internal, 'health'))->state)
        ->toBe(ResolutionState::Redirected);

    // And does not leak onto the default site.
    expect(irResolver()->resolve(irOccurrence('/ir/health-only', LinkKind::Internal, 'default'))->state)
        ->toBe(ResolutionState::Missing);

    // The default list still merges beneath, so it serves the non-default site too.
    expect(irResolver()->resolve(irOccurrence('/health/ir/default-only', LinkKind::Internal, 'health'))->state)
        ->toBe(ResolutionState::Redirected);
});

// A rule whose source carries a query answers that query alone.
it('does not match a query-bearing rule against a bare path', function (): void {
    irMakeRedirects([
        ['source' => '/ir/q?utm=x', 'target_type' => 'url', 'target_url' => '/ir/a', 'enabled' => true, 'order' => 10],
    ]);

    expect(irResolver()->resolve(irOccurrence('/ir/q', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Missing);
});

// An entry in a collection with no route has no URL. It must be skipped rather than keyed, and a
// guard that admitted it would index a null.
it('skips an entry that has no URL when building the routable index', function (): void {
    /** @var Collection $routeless */
    $routeless = CollectionFacade::make('ir_routeless');
    /** @var Collection $routeless */
    $routeless = $routeless->title('IR Routeless');
    $routeless->save();

    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->collection('ir_routeless');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->id('ir-routeless');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->slug('routeless');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->published(true);
    $entry->saveQuietly();

    irMakeEntry('ir-live', 'live', true);

    // The routed entry still resolves, so the routeless one was skipped rather than fatal.
    expect(irResolver()->resolve(irOccurrence('/ir/live', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Ok);
});

/**
 * A published entry stand-in that reports only its URL, as both `url()` and `uri()`.
 */
function irRoutableStub(string $url): Statamic\Entries\Entry
{
    $entry = Mockery::mock(Statamic\Entries\Entry::class);
    $entry->shouldReceive('published')->andReturn(true);
    $entry->shouldReceive('url')->andReturn($url);
    $entry->shouldReceive('uri')->andReturn($url);

    return $entry;
}

it('builds the routable-url index once per site, past a non-string handle and a non-entry', function (): void {
    // A broken loop would leave the index empty and send the lookup to the redirect rules
    GlobalSet::shouldReceive('findByHandle')->never();

    CollectionFacade::shouldReceive('handles')->once()->andReturn(collect([5, IR_COLLECTION]));
    CollectionFacade::shouldReceive('findByHandle')->andReturn(null);

    $query = Mockery::mock(EntryQueryBuilder::class);
    $query->shouldReceive('where')->andReturnSelf();
    $query->shouldReceive('get')->once()->andReturn(collect(['not an entry', irRoutableStub('/ir-routable')]));
    Entry::shouldReceive('query')->once()->andReturn($query);

    $resolver = irResolver();

    expect($resolver->resolve(irOccurrence('/ir-routable', LinkKind::Internal))->state)->toBe(ResolutionState::Ok)
        ->and($resolver->resolve(irOccurrence('/ir-routable', LinkKind::Internal))->state)->toBe(ResolutionState::Ok);
});

it('reads the redirect rules once per site', function (): void {
    CollectionFacade::shouldReceive('handles')->once()->andReturn(collect());
    CollectionFacade::shouldReceive('findByHandle')->andReturn(null);
    GlobalSet::shouldReceive('findByHandle')->once()->with('redirects')->andReturn(null);

    $resolver = irResolver();
    $first = $resolver->resolve(irOccurrence('/ir-nowhere', LinkKind::Internal));
    $second = $resolver->resolve(irOccurrence('/ir-nowhere', LinkKind::Internal));

    expect($second->state)->toBe($first->state);
});

/**
 * An occurrence read from a redirect rule's `target_url` in the `redirects` global.
 *
 * @param  list<string|int>  $path  Segments below the `redirects` field, ending in `target_url`.
 * @param  string  $site  The site the rule applies on.
 */
function irRedirectTargetOccurrence(string $value, array $path = [0, 'redirect', 'target_url'], string $site = 'default'): LinkOccurrence
{
    return new LinkOccurrence(
        ContentItemType::Global,
        'redirects',
        'redirects',
        $site,
        'redirects',
        $path,
        $value,
        LinkKind::Internal,
        false,
    );
}

// A rule's target can be a pattern filled in from the matched request when the rule is served,
// so no entry or route carries it literally and resolving it as a path always reported it
// missing (UAMS-Web/uams-statamic#2257).
it('does not check a redirect rule target written as a pattern', function (string $target): void {
    expect(irResolver()->resolve(irRedirectTargetOccurrence($target))->state)
        ->toBe(ResolutionState::NotChecked);
})->with([
    'a numbered capture reference' => '/ir/section/$1',
    'two capture references' => '/ir/area/$1$2',
    'a braced capture reference' => '/ir/section/${1}',
    'a backslash capture reference' => '/ir/section/\1',
    'a trailing wildcard' => '/ir/section/*',
]);

it('reads a flat rule row the same way as one nested in a set', function (): void {
    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/section/$1', [0, 'target_url']))->state)
        ->toBe(ResolutionState::NotChecked);
});

// A fixed target is a real path, and one that resolves to nothing is still a broken rule.
it('still reports a redirect rule target with no pattern as missing when nothing serves it', function (string $target): void {
    expect(irResolver()->resolve(irRedirectTargetOccurrence($target))->state)
        ->toBe(ResolutionState::Missing);
})->with([
    'a fixed path' => '/ir/nowhere',
    // The redirects package treats only a FINAL `*` as the wildcard; an earlier one is literal.
    'a star before the end' => '/ir/a*b',
    'a dollar sign with no digit' => '/ir/$price',
]);

it('still resolves a fixed redirect rule target that is served', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/live'))->state)
        ->toBe(ResolutionState::Ok);
});

// The exemption belongs to redirect targets only. The same text in page content is an ordinary
// link, and nothing will fill it in.
it('still reports a pattern-shaped path in other content as missing', function (LinkOccurrence $occurrence): void {
    expect(irResolver()->resolve($occurrence)->state)->toBe(ResolutionState::Missing);
})->with([
    'an entry body' => fn (): LinkOccurrence => irOccurrence('/ir/section/$1', LinkKind::Internal),
    'another global set' => fn (): LinkOccurrence => new LinkOccurrence(ContentItemType::Global, 'footer', 'footer', 'default', 'links', [0, 'target_url'], '/ir/section/$1', LinkKind::Internal, false),
    'a redirect rule source' => fn (): LinkOccurrence => irRedirectTargetOccurrence('/ir/section/$1', [0, 'redirect', 'source']),
]);

/**
 * Serve a collection on the prefixed `health` site as well as the default one, so its entries
 * there have a URL.
 */
function irServeOnHealth(string $handle = IR_COLLECTION): void
{
    /** @var Collection $collection */
    $collection = CollectionFacade::findByHandle($handle);
    /** @var Collection $collection */
    $collection = $collection->sites(['default', 'health']);
    $collection->save();
}

// --- a site whose URL carries a path prefix ------------------------------------
//
// The `health` site is served under `/health/`, so an entry there has a `url()` carrying the
// prefix and a site-relative `uri()` without it. A redirect rule's source and target are written
// site-relative, and a rule that names a live entry that way was reported missing
// (UAMS-Web/uams-statamic#2391).

it('reads an entry on a prefixed site with a prefixed url and a site-relative uri', function (): void {
    irServeOnHealth();
    irMakeEntry('ir-health', 'live', true, 'health');

    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::find('ir-health');

    // The premise every case below rests on: the two forms differ by the prefix alone.
    expect($entry->url())->toBe('/health/ir/live')
        ->and($entry->uri())->toBe('/ir/live');
});

it('resolves a redirect rule path on a prefixed site against the site-relative path', function (string $field): void {
    irServeOnHealth();
    irMakeEntry('ir-health', 'live', true, 'health');

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/live', [0, 'redirect', $field], 'health'))->state)
        ->toBe(ResolutionState::Ok);
})->with([
    'a source' => ['source'],
    'a target' => ['target_url'],
]);

// The add-on reads a rule path relative to its site (UAMS-Web/aether-redirects#328), so a path
// written with the prefix is served under the site twice (`/health/health/ir/live`) and works no
// longer: the scan reports it, which is what an editor needs to fix it.
it('reports a redirect rule path written with the site prefix as missing', function (string $field): void {
    irServeOnHealth();
    irMakeEntry('ir-health', 'live', true, 'health');

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/health/ir/live', [0, 'redirect', $field], 'health'))->state)
        ->toBe(ResolutionState::Missing);
})->with([
    'a source' => ['source'],
    'a target' => ['target_url'],
]);

it('resolves a redirect rule path naming the root of a prefixed site', function (): void {
    /** @var Collection $root */
    $root = CollectionFacade::make('ir_root');
    /** @var Collection $root */
    $root = $root->title('IR Root');
    /** @var Collection $root */
    $root = $root->routes('/');
    /** @var Collection $root */
    $root = $root->sites(['default', 'health']);
    $root->save();

    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->collection('ir_root');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->id('ir-health-root');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->slug('home');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->published(true);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->locale('health');
    $entry->saveQuietly();

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/', site: 'health'))->state)
        ->toBe(ResolutionState::Ok);
});

it('still reports a redirect rule path on a prefixed site as missing when nothing serves it', function (bool $published): void {
    irServeOnHealth();
    irMakeEntry('ir-health', 'live', $published, 'health');

    // A path with no entry, and the path of an entry that is not published.
    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/nowhere', site: 'health'))->state)
        ->toBe(ResolutionState::Missing)
        ->and(irResolver()->resolve(irRedirectTargetOccurrence('/ir/live', site: 'health'))->state)
        ->toBe($published ? ResolutionState::Ok : ResolutionState::Missing);
})->with([
    'published' => [true],
    'unpublished' => [false],
]);

// A link written in content is followed as written, so on a prefixed site only the prefixed path
// reaches the entry. The site-relative comparison belongs to redirect rules alone.
it('resolves a link in content on a prefixed site as the front end serves it', function (LinkOccurrence $occurrence, ResolutionState $expected): void {
    irServeOnHealth();
    irMakeEntry('ir-health', 'live', true, 'health');

    expect(irResolver()->resolve($occurrence)->state)->toBe($expected);
})->with([
    'the prefixed path in an entry' => [fn (): LinkOccurrence => irOccurrence('/health/ir/live', LinkKind::Internal, 'health'), ResolutionState::Ok],
    'the site-relative path in an entry' => [fn (): LinkOccurrence => irOccurrence('/ir/live', LinkKind::Internal, 'health'), ResolutionState::Missing],
    'the site-relative path in another field of the redirects global' => [fn (): LinkOccurrence => irRedirectTargetOccurrence('/ir/live', [0, 'redirect', 'message'], 'health'), ResolutionState::Missing],
    'the site-relative path in another global set' => [fn (): LinkOccurrence => new LinkOccurrence(ContentItemType::Global, 'footer', 'footer', 'health', 'links', [0, 'source'], '/ir/live', LinkKind::Internal, false), ResolutionState::Missing],
]);

// A rule matches a request by its path relative to the site, so a link in content, written from
// the host root, reaches a rule on a prefixed site through the prefixed path only, and the bare
// site-relative path lies outside the site and matches nothing (UAMS-Web/aether-redirects#328).
it('matches a link in content on a prefixed site against the site-relative rules', function (string $link, ResolutionState $expected): void {
    irMakeRedirects([], [
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => true, 'order' => 10],
    ]);

    expect(irResolver()->resolve(irOccurrence($link, LinkKind::Internal, 'health'))->state)->toBe($expected);
})->with([
    'the prefixed path' => ['/health/ir/old-path', ResolutionState::Redirected],
    'the site-relative path' => ['/ir/old-path', ResolutionState::Missing],
    'a sibling path that only begins with the prefix' => ['/healthy/ir/old-path', ResolutionState::Missing],
]);

// The same rules, read as rule paths: a rule's target that another rule redirects resolves through
// that rule without being moved into the site again.
it('matches a redirect rule path on a prefixed site against the rules as written', function (): void {
    irMakeRedirects([], [
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => true, 'order' => 10],
    ]);

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/old-path', site: 'health'))->state)
        ->toBe(ResolutionState::Redirected);
});

// The site whose URL a link in content is read against. An occurrence with no site reads the
// default site's, and one whose site is not configured reads as the host root, so the default
// site's rules (merged beneath every site's) still match it.
it('reads a link with no site against the default site URL', function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/main/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => '/health/', 'locale' => 'en_US'],
    ]);
    irMakeRedirects([
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => true, 'order' => 10],
    ]);

    // Read under `/main/`, the link is the rule's source; read from the host root, it is not.
    expect(irResolver()->resolve(irOccurrence('/main/ir/old-path', LinkKind::Internal, ''))->state)
        ->toBe(ResolutionState::Redirected);
});

it('reads a link on a site that is not configured from the host root', function (string $link, ResolutionState $expected): void {
    irMakeRedirects([
        ['source' => '/ir/old-path', 'target_type' => 'url', 'target_url' => '/ir/live', 'enabled' => true, 'order' => 10],
    ]);

    expect(irResolver()->resolve(irOccurrence($link, LinkKind::Internal, 'no_such_site'))->state)->toBe($expected);
})->with([
    'the rule source' => ['/ir/old-path', ResolutionState::Redirected],
    'a path no rule names' => ['/ir/nowhere', ResolutionState::Missing],
]);

// --- where a redirected link ends (#172) ------------------------------------------------------------
//
// The destination is what an editor is told to repoint the link at, so it has to be the address a
// visitor ends at, and a rule that never redirects anyone must not produce one.

/**
 * A rule that sends one path to an address.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function irRule(string $source, string $target, array $overrides = []): array
{
    return ['source' => $source, 'target_type' => 'url', 'target_url' => $target, 'enabled' => true, 'order' => 10, ...$overrides];
}

it('names the current URL of the entry a rule sends a link to', function (mixed $stored): void {
    irMakeEntry('ir-live', 'live', true);
    irMakeRedirects([
        ['source' => '/ir/old-path', 'target_type' => 'entry', 'target_entry' => $stored, 'enabled' => true, 'order' => 10],
    ]);
    Http::fake();

    $resolution = irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal));

    expect($resolution->state)->toBe(ResolutionState::Redirected)
        ->and($resolution->detail)->toBe('/ir/live')
        ->and($resolution->hops)->toBe(1);

    Http::assertNothingSent();
})->with([
    'stored as an id' => ['ir-live'],
    'stored as a list' => [['ir-live']],
]);

it('reports a link whose rule sends it nowhere as missing', function (array $rule): void {
    irMakeEntry('ir-draft', 'draft', false);
    irMakeEntry('ir-live', 'live', true);
    /** @var array<string, mixed> $rule */
    irMakeRedirects([['source' => '/ir/old-path', 'enabled' => true, 'order' => 10, ...$rule]]);

    $resolution = irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal));

    expect($resolution->state)->toBe(ResolutionState::Missing)
        ->and($resolution->detail)->toBe('/ir/old-path');
})->with([
    'an entry that is gone' => [['target_type' => 'entry', 'target_entry' => 'ir-gone']],
    'an unpublished entry' => [['target_type' => 'entry', 'target_entry' => 'ir-draft']],
    'no entry' => [['target_type' => 'entry']],
    'an empty address' => [['target_type' => 'url', 'target_url' => '']],
    'no address' => [['target_type' => 'url']],
    'no address, with a query to add' => [['target_type' => 'url', 'target_query_string' => 'tab=hours']],
    'no target type' => [['target_url' => '/ir/live']],
    'a 403 answer' => [['target_type' => 'url', 'target_url' => '/ir/live', 'response' => '403']],
    'a 404 answer' => [['target_type' => 'url', 'target_url' => '/ir/live', 'response' => '404']],
    'a 410 answer' => [['target_type' => 'url', 'target_url' => '/ir/live', 'response' => '410']],
    'a 451 answer' => [['target_type' => 'url', 'target_url' => '/ir/live', 'response' => 451]],
]);

it('still reports a link as redirected when its rule names a redirect status', function (): void {
    irMakeEntry('ir-live', 'live', true);
    irMakeRedirects([irRule('/ir/old-path', '/ir/live', ['response' => '301'])]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->state)
        ->toBe(ResolutionState::Redirected);
});

it('names the destination as the site serves it, with its prefix', function (array $rule, string $expected): void {
    irMakeEntry('ir-live', 'live', true);
    /** @var array<string, mixed> $rule */
    irMakeRedirects([], [['source' => '/ir/old-path', 'enabled' => true, 'order' => 10, ...$rule]]);

    $resolution = irResolver()->resolve(irOccurrence('/health/ir/old-path', LinkKind::Internal, 'health'));

    expect($resolution->state)->toBe(ResolutionState::Redirected)
        ->and($resolution->detail)->toBe($expected);
})->with([
    'a path' => [['target_type' => 'url', 'target_url' => '/ir/new'], '/health/ir/new'],
    'an address on another host' => [['target_type' => 'url', 'target_url' => 'https://example.com/new'], 'https://example.com/new'],
    // Served from its own site when it has no version on this one, and so outside this site's rules.
    'an entry only another site has' => [['target_type' => 'entry', 'target_entry' => 'ir-live'], '/ir/live'],
]);

it('appends the query a rule adds to its target', function (string $target, mixed $query, string $expected): void {
    irMakeRedirects([irRule('/ir/old-path', $target, ['target_query_string' => $query])]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->detail)->toBe($expected);
})->with([
    'to a bare target' => ['/ir/new', 'tab=hours', '/ir/new?tab=hours'],
    'to a target that has one' => ['/ir/new?a=1', 'tab=hours', '/ir/new?a=1&tab=hours'],
    'an empty one' => ['/ir/new', '', '/ir/new'],
    'none' => ['/ir/new', null, '/ir/new'],
]);

it('follows a chain of rules to its end and counts the hops', function (int $hops, ResolutionState $expected): void {
    irMakeRedirects(array_map(
        static fn (int $n): array => irRule('/ir/hop-'.$n, '/ir/hop-'.($n + 1)),
        range(0, $hops - 1),
    ));

    $resolution = irResolver()->resolve(irOccurrence('/ir/hop-0', LinkKind::Internal));
    $ended = $expected === ResolutionState::Redirected;

    expect($resolution->state)->toBe($expected)
        ->and($resolution->detail)->toBe($ended ? '/ir/hop-'.$hops : '/ir/hop-0')
        ->and($resolution->hops)->toBe($ended ? $hops : 0)
        ->and($resolution->isBroken())->toBe(! $ended);
})->with([
    'three hops' => [3, ResolutionState::Redirected],
    'five hops' => [5, ResolutionState::Redirected],
    'six hops, past the limit' => [6, ResolutionState::RedirectLoop],
]);

it('reports rules that send a link round in a loop as broken', function (): void {
    irMakeRedirects([irRule('/ir/here', '/ir/there'), irRule('/ir/there', '/ir/here')]);

    expect(irResolver()->resolve(irOccurrence('/ir/here', LinkKind::Internal))->state)
        ->toBe(ResolutionState::RedirectLoop);
});

it('ends a chain at the first address that is served', function (string $target): void {
    // The live entry is served before any rule is read, so a rule naming it redirects nobody.
    irMakeEntry('ir-live', 'live', true);
    irMakeRedirects([irRule('/ir/old-path', $target), irRule('/ir/live', '/ir/elsewhere')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->detail->toBe($target)
        ->hops->toBe(1);
})->with([
    'a path' => ['/ir/live'],
    'a path with a query and a section' => ['/ir/live?tab=hours#visit'],
    'a path with a section' => ['/ir/live#visit'],
]);

it('ends a chain that leaves the site, even where a rule names the same path', function (string $target, string $source): void {
    irMakeRedirects([irRule('/ir/old-path', $target), irRule($source, '/ir/elsewhere')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->detail->toBe($target)
        ->hops->toBe(1);
})->with([
    'an absolute address' => ['https://example.com/page', 'https://example.com/page'],
    'a scheme-relative address' => ['//example.com/page', '/example.com/page'],
]);

it('matches the query a destination carries against the next rule', function (): void {
    irMakeRedirects([irRule('/ir/old-path', '/ir/page?p=7'), irRule('/ir/page?p=7', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->hops->toBe(2);
});

it('adds no query to a destination that has none', function (): void {
    irMakeRedirects([irRule('/ir/old-path', '/ir/middle'), irRule('/ir/middle', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->detail)->toBe('/ir/new');
});

it('does not report a rule\'s own source as a link to repoint', function (array $overrides): void {
    /** @var array<string, mixed> $overrides */
    irMakeRedirects([irRule('/ir/old-path', '/ir/new', $overrides)]);

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/old-path', [0, 'redirect', 'source']))->state)
        ->toBe(ResolutionState::Ok);
})->with([
    'a rule that redirects' => [[]],
    'a rule that answers 410' => [['response' => '410']],
]);

it('matches a rule\'s own source whole when it names a query', function (): void {
    irMakeRedirects([irRule('/ir/q?utm=x', '/ir/new')]);

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/q?utm=x', [0, 'redirect', 'source']))->state)
        ->toBe(ResolutionState::Ok);
});

it('reports a rule\'s target that another rule redirects as a link to repoint', function (): void {
    irMakeRedirects([irRule('/ir/middle', '/ir/new')]);

    expect(irResolver()->resolve(irRedirectTargetOccurrence('/ir/middle')))
        ->state->toBe(ResolutionState::Redirected)
        ->detail->toBe('/ir/new');
});

// --- what a visitor's browser does between two redirects (#172) --------------------------------------

it('keeps the query and the section of a link that redirects', function (string $link, string $target, string $expected): void {
    irMakeRedirects([irRule('/ir/old-path', $target)]);

    expect(irResolver()->resolve(irOccurrence($link, LinkKind::Internal)))
        ->state->toBe(ResolutionState::Redirected)
        ->detail->toBe($expected);
})->with([
    'a query' => ['/ir/old-path?utm=1', '/ir/new', '/ir/new?utm=1'],
    'a section' => ['/ir/old-path#hours', '/ir/new', '/ir/new#hours'],
    'both, on an absolute URL' => ['https://www.uams.edu/ir/old-path?utm=1#hours', '/ir/new', '/ir/new?utm=1#hours'],
    'a section the rule replaces' => ['/ir/old-path#hours', '/ir/new#visit', '/ir/new#visit'],
    'a section, to another host' => ['/ir/old-path#hours', 'https://example.com/new', 'https://example.com/new#hours'],
]);

it('keeps the section across a chain of rules', function (): void {
    irMakeRedirects([irRule('/ir/old-path', '/ir/middle#visit'), irRule('/ir/middle', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path#hours', LinkKind::Internal))->detail)->toBe('/ir/new#visit');
});

it('matches a link that carries a query against a rule for that query', function (): void {
    irMakeRedirects([irRule('/ir/q?utm=x', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/q?utm=x', LinkKind::Internal)))
        ->state->toBe(ResolutionState::Redirected)
        ->detail->toBe('/ir/new');
});

/**
 * The address the site is served on, with no trailing slash.
 */
function irOrigin(): string
{
    return rtrim(config()->string('app.url'), '/');
}

it('goes on through a target that names this site by its host', function (string $origin): void {
    irMakeRedirects([irRule('/ir/old-path', $origin.'/ir/middle'), irRule('/ir/middle', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->detail->toBe('/ir/new')
        ->hops->toBe(2);
})->with([
    'as configured' => [fn (): string => irOrigin()],
    'in capitals' => [fn (): string => strtoupper(irOrigin())],
    'with another scheme' => [fn (): string => str_starts_with(irOrigin(), 'https:') ? 'http'.substr(irOrigin(), 5) : 'https'.substr(irOrigin(), 4)],
    'with no scheme' => [fn (): string => (string) strstr(irOrigin(), '//')],
]);

it('names an address on this host without the host', function (string $suffix, string $expected): void {
    irMakeRedirects([irRule('/ir/old-path', irOrigin().$suffix)]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->detail)->toBe($expected);
})->with([
    'a page' => ['/ir/new', '/ir/new'],
    'the bare host' => ['', '/'],
    'the bare host with a query' => ['?a=1', '/?a=1'],
]);

it('reports a rule that adds a slash to its own source as a loop', function (string $prefix): void {
    // The next request is matched without its slash, so the rule answers it again.
    irMakeRedirects([irRule('/ir/old-path', $prefix.'/ir/old-path/')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->state)
        ->toBe(ResolutionState::RedirectLoop);
})->with([
    'as a path' => [''],
    'as an address on this host' => [fn (): string => irOrigin()],
]);

it('reads each hop against the rules of the site it lands on', function (array $rules, array $siteRules, string $expected, int $hops): void {
    /** @var list<array<string, mixed>> $rules */
    /** @var list<array<string, mixed>> $siteRules */
    irMakeRedirects($rules, $siteRules);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->detail->toBe($expected)
        ->hops->toBe($hops);
})->with([
    'a rule of the other site' => [[irRule('/ir/old-path', '/health/ir/middle')], [irRule('/ir/middle', '/ir/new')], '/health/ir/new', 2],
    'a rule of the first site that names the prefixed path' => [[irRule('/ir/old-path', '/health/ir/middle'), irRule('/health/ir/middle', '/ir/never')], [], '/health/ir/middle', 1],
]);

it('ends a chain at a page the other site serves', function (): void {
    irServeOnHealth();
    irMakeEntry('ir-health', 'live', true, 'health');
    irMakeRedirects([irRule('/ir/old-path', '/health/ir/live')], [irRule('/ir/live', '/ir/never')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->detail)->toBe('/health/ir/live');
});

it('names the host of a destination on a site with a host of its own', function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => 'https://enterprise.example/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => 'https://bones.example/', 'locale' => 'en_US'],
    ]);
    irMakeRedirects([irRule('/ir/old-path', 'https://bones.example/ir/middle')], [irRule('/ir/middle', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->detail->toBe('https://bones.example/ir/new')
        ->hops->toBe(2);
});

it('goes on through a target on a site whose URL is written in capitals', function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => 'https://Enterprise.Example/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => 'https://bones.example/', 'locale' => 'en_US'],
    ]);
    irMakeRedirects([irRule('/ir/old-path', 'https://enterprise.example/ir/middle'), irRule('/ir/middle', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->detail->toBe('/ir/new')
        ->hops->toBe(2);
});

it('ends a chain at an address on this host that is under no site', function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/main/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => '/health/', 'locale' => 'en_US'],
    ]);
    irMakeRedirects([irRule('/ir/old-path', irOrigin().'/outside'), irRule('/outside', '/ir/never')]);

    expect(irResolver()->resolve(irOccurrence('/main/ir/old-path', LinkKind::Internal)))
        ->detail->toBe('/outside')
        ->hops->toBe(1);
});

it('sends a target with no leading slash to the host root', function (): void {
    irMakeRedirects([irRule('/ir/old-path', 'ir/middle'), irRule('/ir/middle', 'https://example.com/new')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal)))
        ->detail->toBe('https://example.com/new')
        ->hops->toBe(2);
});

it('leaves a target that is not a web address as it is', function (): void {
    irMakeRedirects([irRule('/ir/old-path', 'mailto:uhura@example.com')]);

    expect(irResolver()->resolve(irOccurrence('/ir/old-path', LinkKind::Internal))->detail)->toBe('mailto:uhura@example.com');
});

/**
 * A default-site entry with a version of its own on the prefixed site.
 */
function irMakeLocalizedEntry(bool $published): void
{
    irServeOnHealth();
    irMakeEntry('ir-origin-entry', 'live', true);
    $origin = Entry::find('ir-origin-entry');
    $localized = $origin instanceof Statamic\Entries\Entry ? $origin->makeLocalization('health') : null;

    if (! $localized instanceof Statamic\Entries\Entry) {
        throw new RuntimeException('Statamic made no localization.');
    }

    $localized->id('ir-health-version');
    $localized->slug('live-on-health');
    $localized->published($published);
    $localized->saveQuietly();
}

it('names an entry target by its version on the link\'s own site', function (bool $published, ResolutionState $state, string $detail): void {
    irMakeLocalizedEntry($published);
    irMakeRedirects([], [['source' => '/ir/old-path', 'target_type' => 'entry', 'target_entry' => ['ir-origin-entry'], 'enabled' => true, 'order' => 10]]);

    expect(irResolver()->resolve(irOccurrence('/health/ir/old-path', LinkKind::Internal, 'health')))
        ->state->toBe($state)
        ->detail->toBe($detail);
})->with([
    'published' => [true, ResolutionState::Redirected, '/health/ir/live-on-health'],
    'not published' => [false, ResolutionState::Missing, '/health/ir/old-path'],
]);

it('reads a WordPress permalink from its rule, although the home page is live', function (string $link, ResolutionState $expected): void {
    /** @var Collection $home */
    $home = CollectionFacade::make('ir_home');
    $home->routes('/');
    $home->save();
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection('ir_home');
    $entry->id('ir-home');
    $entry->slug('home');
    $entry->locale('default');
    $entry->published(true);
    $entry->saveQuietly();
    irMakeRedirects([irRule('/?p=1701', '/ir/new')]);

    expect(irResolver()->resolve(irOccurrence($link, LinkKind::Internal))->state)->toBe($expected);
})->with([
    'a permalink with a rule' => ['/?p=1701', ResolutionState::Redirected],
    'a permalink with no rule' => ['/?p=1702', ResolutionState::Missing],
    'the home page' => ['/', ResolutionState::Ok],
    'the home page with another query' => ['/?sp=1', ResolutionState::Ok],
    'the home page with a query that begins like one' => ['/?p=1a', ResolutionState::Ok],
]);

it('still checks a page that carries a query like a permalink\'s', function (): void {
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->resolve(irOccurrence('/ir/live?p=1', LinkKind::Internal))->state)->toBe(ResolutionState::Ok);
});

// --- #176: the address of the page a link leads to ----------------------------------------------------

it('gives the absolute address of the page an internal link leads to, without its fragment', function (string $value, LinkKind $kind, ?string $expected): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => 'https://enterprise.example/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => 'https://bones.example/', 'locale' => 'en_US'],
    ]);
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->pageUrl(irOccurrence($value, $kind)))->toBe($expected);
})->with([
    'a path' => ['/ir/live?tab=1#hours', LinkKind::Internal, 'https://enterprise.example/ir/live?tab=1'],
    'an address on its own site' => ['https://enterprise.example/ir/live#hours', LinkKind::Internal, 'https://enterprise.example/ir/live'],
    'an address on another site' => ['https://bones.example/ir/live#hours', LinkKind::Internal, 'https://bones.example/ir/live'],
    'an address no site serves' => ['https://klingon.example/#hours', LinkKind::Internal, null],
    'an entry' => ['entry::ir-live#hours', LinkKind::EntryReference, 'https://enterprise.example/ir/live'],
    'an entry that is gone' => ['entry::ir-gone#hours', LinkKind::EntryReference, null],
    'an entry reference with no id' => ['entry::#hours', LinkKind::EntryReference, null],
    'an entry reference with nothing after it' => ['entry::', LinkKind::EntryReference, null],
]);

it('gives the address of the entry on the site the link is on', function (): void {
    irServeOnHealth();
    irMakeEntry('ir-health-only', 'health-only', true, 'health');

    // The entry has no localization on the default site, so a link there leads nowhere
    expect(irResolver()->pageUrl(irOccurrence('entry::ir-health-only#hours', LinkKind::EntryReference)))->toBeNull()
        ->and(irResolver()->pageUrl(irOccurrence('entry::ir-health-only#hours', LinkKind::EntryReference, 'health')))->toEndWith('/ir/health-only');
});

it('gives no address for an entry in a collection without pages', function (): void {
    /** @var Collection $collection */
    $collection = CollectionFacade::find(IR_COLLECTION);
    $collection->routes([]);
    $collection->save();
    irMakeEntry('ir-live', 'live', true);

    expect(irResolver()->pageUrl(irOccurrence('entry::ir-live#hours', LinkKind::EntryReference)))->toBeNull();
});

it('gives no address for an entry that redirects', function (): void {
    irMakeEntry('ir-live', 'live', true);
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::find('ir-live');
    $entry->set('redirect', 'https://klingon.example/');
    $entry->saveQuietly();

    // The address it leads to is on another host, so this install has no page to render for it
    expect(irResolver()->pageUrl(irOccurrence('entry::ir-live#hours', LinkKind::EntryReference)))->toBeNull();
});

it('gives no address for the path a redirect rule is written with', function (): void {
    $occurrence = new LinkOccurrence(ContentItemType::Global, 'redirects', 'redirects', 'default', 'redirects', [0, 'target_url'], '/ir/live#hours', LinkKind::Internal, false);

    expect(irResolver()->pageUrl($occurrence))->toBeNull();
});
