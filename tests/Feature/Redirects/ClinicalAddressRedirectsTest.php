<?php

declare(strict_types=1);

use App\Console\Commands\GenerateClinicalAddressRedirects;
use App\Services\Redirects\ClinicalAddressRedirects;
use App\Services\Redirects\StoredRedirectSources;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Redirects\Services\MarketingRedirectStore;
use UAMSWeb\Aether\Redirects\Services\NotFoundRedirectResolver;

/**
 * The redirects from the WordPress provider addresses to the clinical profiles, and from the
 * three WordPress clinical lists to theirs (#2774): what the command writes, what
 * `aether-redirects` then answers an old address with, and how it shares the addresses with
 * the add-on's migration redirect command.
 *
 * @command  php artisan test --compact tests/Feature/Redirects/ClinicalAddressRedirectsTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(ClinicalAddressRedirects::class, StoredRedirectSources::class, GenerateClinicalAddressRedirects::class);

const CLINICAL_ADDRESS_COMMAND = 'content:generate-clinical-address-redirects';

beforeEach(function (): void {
    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::make('redirects');
    $set->title('Redirects');
    $set->sites(['default' => null, 'health' => null]);
    $set->save();
    storeClinicalAddressRules([]);

    foreach ([
        'pages' => ['health', '/{slug}'],
        'people' => ['default', '/people/{slug}'],
        'clinical_locations' => ['health', '/location/{slug}'],
        'clinical_resources' => ['health', '/clinical-resource/{slug}'],
    ] as $handle => [$site, $route]) {
        /** @var Statamic\Entries\Collection $collection */
        $collection = Collection::make($handle);
        $collection->sites([$site]);
        $collection->routes($route);
        $collection->save();
    }

    foreach (['people' => 'provider', 'clinical_locations' => 'location', 'clinical_resources' => 'clinical-resource'] as $handle => $slug) {
        clinicalAddressEntry('pages', "list-{$slug}", ['title' => $slug], slug: $slug);
        mountClinicalAddressList($handle, "list-{$slug}");
    }

    clinicalAddressEntry('clinical_locations', 'sickbay', ['title' => 'Sickbay']);
});

/**
 * Store redirect rows on the default site's list.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function storeClinicalAddressRules(array $rows): void
{
    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::findByHandle('redirects');

    foreach (['default' => $rows, 'health' => []] as $site => $siteRows) {
        /** @var Variables $variables */
        $variables = $set->in($site) ?? $set->makeLocalization($site);
        $variables->data(['redirects' => $siteRows]);
        $variables->save();
    }
}

/** Mount a collection on a page, or on none. */
function mountClinicalAddressList(string $handle, ?string $page): void
{
    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::findByHandle($handle);
    $collection->mount($page);
    $collection->save();
}

/**
 * Save an entry whose id is also its slug, unless one is given.
 *
 * @param  array<string, mixed>  $data
 */
function clinicalAddressEntry(string $collection, string $id, array $data, ?string $slug = null, bool $published = true): void
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection($collection);
    $entry->locale($collection === 'people' ? 'default' : 'health');
    $entry->id($id);
    $entry->slug($slug ?? $id);
    $entry->published($published);
    $entry->data($data);
    $entry->saveQuietly();
}

/**
 * Save a person who has a clinical profile, unless the data given says otherwise.
 *
 * @param  array<string, mixed>  $data
 */
function clinicalAddressPerson(string $slug, array $data = [], bool $published = true): void
{
    clinicalAddressEntry('people', $slug, [
        'title' => $slug,
        'original_wordpress_url' => "https://uamshealth.com/provider/{$slug}/",
        'searchable' => true,
        'uams_worker_query' => true,
        'uams_worker_subtype' => 'employee',
        'uams_employee_subtype' => 'regular',
        'trainee_type' => 'none',
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'clinical_locations' => ['sickbay'],
        'credentials' => ['m-d'],
        ...$data,
    ], published: $published);
}

/**
 * The stored rules, keyed by source.
 *
 * @return array<string, array<string, mixed>>
 */
function clinicalAddressRules(): array
{
    $rules = [];

    foreach (app(MarketingRedirectStore::class)->all() as $row) {
        $rules[mustBeString($row['source'] ?? null, 'a rule source')] = $row;
    }

    return $rules;
}

/** Where a request for a path on the root site is sent with a `301`, or null when no rule answers. */
function clinicalAddressTarget(string $path): ?string
{
    $request = Request::create(url($path));
    app()->instance('request', $request);
    $response = app(NotFoundRedirectResolver::class)->responseFor($request);

    if ($response?->getStatusCode() !== 301) {
        return null;
    }

    return parse_url((string) $response->headers->get('Location'), PHP_URL_PATH) ?: null;
}

it('sends an old address to its page on the health site', function (string $address, string $target): void {
    clinicalAddressPerson('leonard-mccoy');
    // The slug and the host here differ from WordPress's, so the source must come from the address's path
    clinicalAddressPerson('beverly-crusher', ['original_wordpress_url' => 'http://export.test/provider/beverly-howard']);

    expect(Artisan::call(CLINICAL_ADDRESS_COMMAND))->toBe(0)
        ->and(Artisan::output())->toContain('Wrote 5 redirects. 0 addresses already had one. 0 people have no clinical profile')
        ->and(clinicalAddressTarget($address))->toBe($target);
})->with([
    'a provider' => ['/provider/leonard-mccoy/', '/health/provider/leonard-mccoy'],
    'a provider whose slug changed' => ['/provider/beverly-howard', '/health/provider/beverly-crusher'],
    'the provider list' => ['/provider/', '/health/provider'],
    'the location list' => ['/location', '/health/location'],
    'the clinical resource list' => ['/clinical-resource', '/health/clinical-resource'],
]);

it('leaves the rest of the clinical addresses to the migration redirects that run after it', function (): void {
    clinicalAddressPerson('leonard-mccoy');
    // No credential, so no clinical profile
    clinicalAddressPerson('spock', ['credentials' => []]);
    clinicalAddressEntry('clinical_locations', 'deck-five', ['original_wordpress_url' => 'https://uamshealth.com/location/deck-five/']);
    clinicalAddressEntry('clinical_resources', 'first-aid', ['original_wordpress_url' => 'https://uamshealth.com/clinical-resource/first-aid/']);

    Artisan::call(CLINICAL_ADDRESS_COMMAND);

    expect(Artisan::output())->toContain('1 people have no clinical profile')
        ->and(clinicalAddressTarget('/provider/spock/'))->toBeNull();

    Artisan::call('content:generate-migration-redirects');

    expect(clinicalAddressTarget('/provider/leonard-mccoy/'))->toBe('/health/provider/leonard-mccoy')
        ->and(clinicalAddressTarget('/provider/spock/'))->toBe('/people/spock')
        ->and(clinicalAddressTarget('/location/deck-five/'))->toBe('/health/location/deck-five')
        ->and(clinicalAddressTarget('/clinical-resource/first-aid/'))->toBe('/health/clinical-resource/first-aid');
});

it('stores approved rules that come after a hand-written one', function (string $source, array $target, string $notes): void {
    clinicalAddressPerson('leonard-mccoy');

    Artisan::call(CLINICAL_ADDRESS_COMMAND);

    $rule = clinicalAddressRules()[$source];

    expect($rule['id'])->toBeUuid();
    unset($rule['id']);

    expect($rule)->toBe([
        'type' => 'redirect',
        'enabled' => true,
        'status' => 'approved',
        'source' => $source,
        'use_regex' => false,
        ...$target,
        'response' => '301',
        'order' => 40,
        'notes' => $notes,
    ]);
})->with([
    'a provider' => ['/provider/leonard-mccoy', ['target_type' => 'url', 'target_url' => '/health/provider/leonard-mccoy'], 'WordPress provider address (#2774).'],
    // By entry, so the rule follows the page when it is renamed
    'a list' => ['/provider', ['target_type' => 'entry', 'target_entry' => ['list-provider']], 'WordPress clinical list address (#2774).'],
]);

it('writes no rule for a person whose profile no visitor can open', function (array $data, bool $published): void {
    /** @var array<string, mixed> $data */
    clinicalAddressPerson('spock', $data, $published);

    Artisan::call(CLINICAL_ADDRESS_COMMAND);

    expect(array_keys(clinicalAddressRules()))->toBe(['/provider', '/location', '/clinical-resource'])
        ->and(Artisan::output())->toContain('1 people have no clinical profile');
})->with([
    'unpublished' => [[], false],
    'for editors only' => [['editors_only' => true], true],
    'not a provider' => [['clinical_role_query' => false], true],
]);

it('passes over a person whose WordPress address is not a provider address', function (mixed $url): void {
    clinicalAddressPerson('spock', ['original_wordpress_url' => $url]);

    Artisan::call(CLINICAL_ADDRESS_COMMAND);

    expect(array_keys(clinicalAddressRules()))->toBe(['/provider', '/location', '/clinical-resource'])
        ->and(Artisan::output())->toContain('0 people have no clinical profile');
})->with([
    'none' => [null],
    'the university directory' => ['https://www.uams.edu/people/spock/'],
    'a deeper path' => ['https://uamshealth.com/provider/spock/more/'],
    'a prefixed path' => ['https://uamshealth.com/site/provider/spock/'],
    'not a URL' => ['http:///provider/spock/'],
]);

it('keeps a rule an address already has, and adds nothing on a second run', function (): void {
    storeClinicalAddressRules([
        ['type' => 'redirect', 'source' => '/location', 'use_regex' => true],
        ['type' => 'redirect', 'source' => '/Provider/Leonard-McCoy/', 'target_type' => 'url', 'target_url' => '/sickbay'],
        ['type' => 'redirect', 'source' => '/provider', 'target_type' => 'url', 'target_url' => '/crew'],
    ]);
    clinicalAddressPerson('leonard-mccoy');

    Artisan::call(CLINICAL_ADDRESS_COMMAND);

    // The pattern does not count as the location list's rule
    expect(Artisan::output())->toContain('Wrote 2 redirects. 2 addresses already had one.')
        ->and(app(MarketingRedirectStore::class)->all())->toHaveCount(5)
        ->and(clinicalAddressTarget('/provider/leonard-mccoy'))->toBe('/sickbay')
        ->and(clinicalAddressTarget('/provider'))->toBe('/crew');

    Artisan::call(CLINICAL_ADDRESS_COMMAND);

    expect(Artisan::output())->toContain('Wrote 0 redirects. 4 addresses already had one.')
        ->and(app(MarketingRedirectStore::class)->all())->toHaveCount(5);
});

it('gives an address two people carry to the first of them by slug', function (): void {
    foreach (['mccoy-2', 'mccoy'] as $slug) {
        clinicalAddressPerson($slug, ['original_wordpress_url' => 'https://uamshealth.com/provider/leonard-mccoy/']);
    }

    Artisan::call(CLINICAL_ADDRESS_COMMAND);

    expect(clinicalAddressTarget('/provider/leonard-mccoy'))->toBe('/health/provider/mccoy')
        ->and(app(MarketingRedirectStore::class)->all())->toHaveCount(4);
});

it('writes nothing on a dry run', function (): void {
    clinicalAddressPerson('leonard-mccoy');

    expect(Artisan::call(CLINICAL_ADDRESS_COMMAND, ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Would write 4 redirects.')
        ->and(app(MarketingRedirectStore::class)->all())->toBe([]);
});

it('stops and writes nothing when a page to redirect to is missing', function (Closure $arrange, string $message): void {
    clinicalAddressPerson('leonard-mccoy');
    $arrange();

    expect(Artisan::call(CLINICAL_ADDRESS_COMMAND))->toBe(1)
        ->and(Artisan::output())->toContain($message)
        ->and(app(MarketingRedirectStore::class)->all())->toBe([]);
})->with([
    'a list with no page' => [fn () => mountClinicalAddressList('clinical_locations', null), 'The `clinical_locations` collection is not mounted'],
    'a list on a draft' => [function (): void {
        clinicalAddressEntry('pages', 'draft-list', ['title' => 'Draft'], published: false);
        mountClinicalAddressList('clinical_resources', 'draft-list');
    }, 'The `clinical_resources` collection is not mounted'],
    'no clinical profiles' => [fn () => config(['people_lenses.lenses.provider' => false]), 'The health site has no clinical profiles'],
    'clinical profiles on another site only' => [fn () => config(['people_lenses.lenses.provider' => ['template' => 'people/provider/show', 'route' => 'provider/{slug}', 'sites' => ['default']]]), 'The health site has no clinical profiles'],
]);
