<?php

declare(strict_types=1);

use App\Console\Commands\GenerateRetiredClinicalRedirects;
use App\Services\Redirects\RetiredClinicalRedirects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\Variables;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Redirects\Services\MarketingRedirectStore;
use UAMSWeb\Aether\Redirects\Services\NotFoundRedirectResolver;

/**
 * The redirects from the retired WordPress condition and treatment addresses to their
 * areas of expertise (#159): what the command writes, and what `aether-redirects` then
 * answers a request for an old address with.
 *
 * @command  php artisan test --compact tests/Feature/Redirects/RetiredClinicalRedirectsTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(RetiredClinicalRedirects::class, GenerateRetiredClinicalRedirects::class);

const RETIRED_CLINICAL_INDEX = 'retired-clinical-index';

beforeEach(function (): void {
    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::make('redirects');
    $set->title('Redirects');
    $set->sites(['default' => null, 'health' => null]);
    $set->save();
    storeRetiredClinicalRules([]);

    foreach (['pages' => '/{slug}', 'clinical_expertise' => '/expertise/{slug}', 'clinical_conditions' => null, 'clinical_services' => null] as $handle => $route) {
        /** @var Statamic\Entries\Collection $collection */
        $collection = Collection::make($handle);
        $collection->sites(['health']);

        if ($route !== null) {
            $collection->routes($route);
        }

        $collection->save();
    }

    retiredClinicalEntry('pages', RETIRED_CLINICAL_INDEX, ['slug' => 'expertise']);
    mountRetiredClinicalExpertise(RETIRED_CLINICAL_INDEX);
});

/**
 * Store redirect rows on the default site's list.
 *
 * @param  list<array<string, mixed>>  $rows  The rows.
 */
function storeRetiredClinicalRules(array $rows): void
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

/**
 * Mount the areas of expertise on a page, or on none.
 */
function mountRetiredClinicalExpertise(?string $page): void
{
    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::findByHandle('clinical_expertise');
    $collection->mount($page);
    $collection->save();
}

/**
 * Save an entry on the `health` site.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, which is also its slug unless `slug` is given.
 * @param  array{slug?: string, published?: bool, blueprint?: string, data?: array<string, mixed>}  $options
 */
function retiredClinicalEntry(string $collection, string $id, array $options = []): void
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection($collection);
    $entry->locale('health');
    $entry->id($id);
    $entry->slug($options['slug'] ?? $id);
    $entry->published($options['published'] ?? true);

    if (isset($options['blueprint'])) {
        $entry->blueprint($options['blueprint']);
    }

    $entry->data(['title' => $id, ...($options['data'] ?? [])]);
    $entry->saveQuietly();
}

/**
 * Save an area of expertise.
 */
function retiredClinicalArea(string $id, bool $published = true, string $blueprint = 'clinical_expertise'): void
{
    retiredClinicalEntry('clinical_expertise', $id, ['published' => $published, 'blueprint' => $blueprint]);
}

/**
 * The stored rules, keyed by source.
 *
 * @return array<string, array<string, mixed>>
 */
function storedRetiredClinicalRules(): array
{
    $rules = [];

    foreach (app(MarketingRedirectStore::class)->all() as $row) {
        $source = $row['source'] ?? null;

        if (is_string($source)) {
            $rules[$source] = $row;
        }
    }

    return $rules;
}

/**
 * What the add-on answers a request for a path on the `health` site with.
 *
 * @return array{status: int|null, path: string|null, query: array<array-key, mixed>}
 */
function serveRetiredClinicalAddress(string $path): array
{
    /** @var Statamic\Sites\Site $site */
    $site = Site::get('health');
    $request = Request::create(rtrim(mustBeString($site->absoluteUrl(), 'the health site URL'), '/').$path);
    app()->instance('request', $request);

    $response = app(NotFoundRedirectResolver::class)->responseFor($request);
    $location = (string) $response?->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return [
        'status' => $response?->getStatusCode(),
        'path' => parse_url($location, PHP_URL_PATH) ?: null,
        'query' => $query,
    ];
}

it('sends an old address to its area of expertise, or an archive to the index, with the tracking parameters', function (string $address, string $target, array $query): void {
    retiredClinicalArea('eye-care');
    retiredClinicalArea('surgery');
    retiredClinicalEntry('clinical_conditions', 'refractive-error', ['data' => [
        'original_wordpress_url' => 'https://uamshealth.com/condition/refractive-error/',
        'clinical_expertise' => ['eye-care'],
    ]]);
    // The slug and the host here differ from WordPress's, so the rule must come from the address's path
    retiredClinicalEntry('clinical_services', 'laparoscopy', ['data' => [
        'original_wordpress_url' => 'http://export.test/treatment/laparoscopic-surgery',
        'clinical_expertise' => ['surgery'],
    ]]);

    expect(Artisan::call('content:generate-retired-clinical-redirects'))->toBe(0)
        ->and(Artisan::output())->toContain('Wrote 4 redirects. 0 addresses already had one.')
        ->and(serveRetiredClinicalAddress($address))->toBe([
            'status' => 301,
            'path' => $target,
            'query' => $query,
        ]);
})->with([
    'single condition' => ['/condition/refractive-error/', '/health/expertise/eye-care', [
        'utm_source' => 'uamshealth.com/condition/refractive-error',
        'utm_medium' => 'redirects',
        'utm_campaign' => 'redirects_404',
        'utm_content' => 'single-condition',
        'utm_specs' => 'refractive-error',
    ]],
    'single treatment' => ['/treatment/laparoscopic-surgery', '/health/expertise/surgery', [
        'utm_source' => 'uamshealth.com/treatment/laparoscopic-surgery',
        'utm_medium' => 'redirects',
        'utm_campaign' => 'redirects_404',
        'utm_content' => 'single-treatment',
        'utm_specs' => 'laparoscopic-surgery',
    ]],
    'condition archive' => ['/condition/', '/health/expertise', [
        'utm_source' => 'uamshealth.com/condition',
        'utm_medium' => 'redirects',
        'utm_campaign' => 'redirects_404',
        'utm_content' => 'archive-condition',
    ]],
    'treatment archive' => ['/treatment', '/health/expertise', [
        'utm_source' => 'uamshealth.com/treatment',
        'utm_medium' => 'redirects',
        'utm_campaign' => 'redirects_404',
        'utm_content' => 'archive-treatment',
    ]],
]);

it('stores an approved rule that targets the entry, after a hand-written rule', function (): void {
    retiredClinicalArea('eye-care');
    retiredClinicalEntry('clinical_conditions', 'refractive-error', ['data' => [
        'original_wordpress_url' => 'https://uamshealth.com/condition/refractive-error/',
        'clinical_expertise' => ['eye-care'],
    ]]);

    Artisan::call('content:generate-retired-clinical-redirects');

    $rule = storedRetiredClinicalRules()['/condition/refractive-error'];

    expect($rule['id'])->toBeUuid();
    unset($rule['id']);

    expect($rule)->toBe([
        'type' => 'redirect',
        'enabled' => true,
        'status' => 'approved',
        'source' => '/condition/refractive-error',
        'use_regex' => false,
        'target_type' => 'entry',
        'target_entry' => ['eye-care'],
        'target_query_string' => 'utm_source='.rawurlencode('uamshealth.com/condition/refractive-error').'&utm_medium=redirects&utm_campaign=redirects_404&utm_content=single-condition&utm_specs=refractive-error',
        'response' => '301',
        'order' => 40,
        'notes' => 'Retired WordPress condition address (#159).',
    ]);
});

it('takes the first published area of expertise in the stored order', function (): void {
    retiredClinicalArea('draft-area', published: false);
    retiredClinicalArea('content-page', blueprint: 'basic_page');
    retiredClinicalArea('second-area');
    retiredClinicalArea('another-area');
    retiredClinicalEntry('clinical_conditions', 'flu', ['data' => [
        'original_wordpress_url' => 'https://uamshealth.com/condition/flu/',
        'clinical_expertise' => [7, 'missing-area', 'draft-area', 'content-page', 'second-area', 'another-area'],
    ]]);

    Artisan::call('content:generate-retired-clinical-redirects');

    expect(storedRetiredClinicalRules()['/condition/flu']['target_entry'])->toBe(['second-area'])
        ->and(Artisan::output())->not->toContain('No published area');
});

it('sends an entry with no published area of expertise to the index, and names it', function (array $data): void {
    /** @var array<string, mixed> $data */
    retiredClinicalArea('draft-area', published: false);
    retiredClinicalEntry('clinical_conditions', 'flu', ['data' => [
        'original_wordpress_url' => 'https://uamshealth.com/condition/flu/',
        ...$data,
    ]]);

    Artisan::call('content:generate-retired-clinical-redirects');

    expect(storedRetiredClinicalRules()['/condition/flu']['target_entry'])->toBe([RETIRED_CLINICAL_INDEX])
        ->and(Artisan::output())->toContain('No published area of expertise, sent to the expertise index: clinical_conditions/flu');
})->with([
    'none stored' => [[]],
    'only a draft' => [['clinical_expertise' => ['draft-area']]],
]);

it('writes no rule for an entry without a usable WordPress address, names it, and goes on', function (mixed $url): void {
    retiredClinicalEntry('clinical_conditions', 'a-condition', ['data' => ['original_wordpress_url' => $url]]);
    retiredClinicalEntry('clinical_conditions', 'flu', ['data' => ['original_wordpress_url' => 'https://uamshealth.com/condition/flu/']]);

    Artisan::call('content:generate-retired-clinical-redirects');

    expect(array_keys(storedRetiredClinicalRules()))->toBe(['/condition', '/condition/flu', '/treatment'])
        ->and(Artisan::output())->toContain('No WordPress address of the expected form, no redirect: clinical_conditions/a-condition');
})->with([
    'none' => [null],
    'a draft link' => ['https://uamshealth.com/?post_type=condition&p=12'],
    'another post type' => ['https://uamshealth.com/treatment/a-condition/'],
    'a deeper path' => ['https://uamshealth.com/condition/a-condition/more/'],
    'a prefixed path' => ['https://uamshealth.com/site/condition/a-condition/'],
    'not a URL' => ['http:///condition/a-condition'],
]);

it('passes over an unpublished condition', function (): void {
    retiredClinicalEntry('clinical_conditions', 'flu', [
        'published' => false,
        'data' => ['original_wordpress_url' => 'https://uamshealth.com/condition/flu/'],
    ]);

    Artisan::call('content:generate-retired-clinical-redirects');

    expect(array_keys(storedRetiredClinicalRules()))->toBe(['/condition', '/treatment']);
});

it('keeps a rule an address already has, and adds nothing on a second run', function (): void {
    storeRetiredClinicalRules([
        ['type' => 'redirect', 'enabled' => true],
        ['type' => 'redirect', 'source' => '/treatment', 'use_regex' => true],
        ['type' => 'redirect', 'source' => '/Condition/Flu/', 'target_type' => 'url', 'target_url' => '/flu-season'],
    ]);
    retiredClinicalEntry('clinical_conditions', 'flu', ['data' => ['original_wordpress_url' => 'https://uamshealth.com/condition/flu/']]);

    Artisan::call('content:generate-retired-clinical-redirects');

    // The hand-written address is kept; the pattern does not count as the archive's rule
    expect(Artisan::output())->toContain('Wrote 2 redirects. 1 addresses already had one.')
        ->and(app(MarketingRedirectStore::class)->all())->toHaveCount(5);

    Artisan::call('content:generate-retired-clinical-redirects');

    expect(Artisan::output())->toContain('Wrote 0 redirects. 3 addresses already had one.')
        ->and(app(MarketingRedirectStore::class)->all())->toHaveCount(5);
});

it('keeps its rule when the migration redirects are planned afterward while the entries have pages', function (): void {
    retiredClinicalArea('eye-care');
    retiredClinicalEntry('clinical_conditions', 'refractive-error', ['data' => [
        'original_wordpress_url' => 'https://uamshealth.com/condition/refractive-error/',
        'clinical_expertise' => ['eye-care'],
    ]]);
    /** @var Statamic\Entries\Collection $conditions */
    $conditions = Collection::findByHandle('clinical_conditions');
    $conditions->routes('/condition/{slug}');
    $conditions->save();

    Artisan::call('content:generate-retired-clinical-redirects');
    Artisan::call('content:generate-migration-redirects');

    // A rule to the page itself would answer the page's address with itself once the route is gone
    expect(storedRetiredClinicalRules()['/condition/refractive-error'])
        ->toHaveKey('target_entry', ['eye-care'])
        ->not->toHaveKey('target_url');
});

it('writes one rule for an address two entries carry', function (): void {
    foreach (['flu', 'flu-2'] as $id) {
        retiredClinicalEntry('clinical_conditions', $id, ['data' => ['original_wordpress_url' => 'https://uamshealth.com/condition/flu/']]);
    }

    Artisan::call('content:generate-retired-clinical-redirects');

    expect(Artisan::output())->toContain('Wrote 3 redirects. 1 addresses already had one.')
        ->and(app(MarketingRedirectStore::class)->all())->toHaveCount(3);
});

it('gives an address two entries carry to the first of them by slug', function (): void {
    // Saved in reverse, and named so that their file names sort in reverse too: `-` comes before `.`
    foreach (['pain-back-low', 'pain-back', 'pain'] as $id) {
        retiredClinicalArea("area-{$id}");
        retiredClinicalEntry('clinical_conditions', $id, ['data' => [
            'original_wordpress_url' => 'https://uamshealth.com/condition/pain/',
            'clinical_expertise' => ["area-{$id}"],
        ]]);
    }

    Artisan::call('content:generate-retired-clinical-redirects');

    expect(storedRetiredClinicalRules()['/condition/pain']['target_entry'])->toBe(['area-pain']);
});

it('writes nothing on a dry run', function (): void {
    expect(Artisan::call('content:generate-retired-clinical-redirects', ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Would write 2 redirects.')
        ->and(app(MarketingRedirectStore::class)->all())->toBe([]);
});

it('stops when the areas of expertise have no published index page', function (Closure $arrange): void {
    $arrange();

    expect(Artisan::call('content:generate-retired-clinical-redirects'))->toBe(1)
        ->and(Artisan::output())->toContain('The areas of expertise are not mounted on a published page')
        ->and(app(MarketingRedirectStore::class)->all())->toBe([]);
})->with([
    'not mounted' => [fn () => mountRetiredClinicalExpertise(null)],
    'mounted on a draft' => [function (): void {
        retiredClinicalEntry('pages', 'draft-index', ['published' => false]);
        mountRetiredClinicalExpertise('draft-index');
    }],
    'no collection' => [function (): void {
        /** @var Statamic\Entries\Collection $collection */
        $collection = Collection::findByHandle('clinical_expertise');
        $collection->delete();
    }],
]);
