<?php

declare(strict_types=1);

use App\Services\Seo\PaginatedCanonical;
use App\Support\Redirects\DeletedEntryRedirectCapture;
use Statamic\Entries\Collection as EntriesCollection;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\YAML;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\Tree;
use Tests\Support\ContentSubmodule;
use Tests\Support\EntriesTermsAndTreesIsolatedTestCase;
use Tests\Support\NullDeletedEntryRedirectCapture;
use UAMSWeb\Aether\WordPressMigrationRedirects\Services\MigrationRedirectGenerator;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

uses(EntriesTermsAndTreesIsolatedTestCase::class);

covers(PaginatedCanonical::class);

/*
|--------------------------------------------------------------------------
| The clinical landing pages on the health site (#2768, #2769)
|--------------------------------------------------------------------------
|
| The provider directory and the location list answer at the addresses they
| have on uamshealth.com, `/provider` and `/location`, as the clinical resources do
| at `/clinical-resource`, and the three pages the clinical collections are mounted
| on list their entries. Each case requests
| the stored page, so it fails when the page's slug or template is wrong, which
| rendering the list template by itself cannot show.
|
*/

/**
 * Save a published entry on the health site, quietly, and return its id.
 *
 * @param  array<string, mixed>  $data
 */
function saveClinicalListEntry(string $collection, string $slug, string $title, array $data = []): string
{
    $id = "clinical-list-{$slug}";
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->id($id);
    $entry->collection($collection);
    $entry->blueprint(match ($collection) {
        'clinical_locations' => 'location',
        'clinical_resources' => 'article',
        'people' => 'person',
        default => $collection,
    });
    $entry->locale($collection === 'people' ? 'default' : 'health');
    $entry->slug($slug);
    $entry->data(['title' => $title, ...$data]);
    $entry->saveQuietly();

    return $id;
}

/**
 * Place entries in a collection's tree on the health site.
 *
 * @param  list<array<string, mixed>>  $branches
 */
function placeClinicalListEntries(string $collection, array $branches): void
{
    $structure = mustBe(
        CollectionStructure::class,
        mustBe(EntriesCollection::class, Collection::findByHandle($collection), $collection)->structure(),
        "the {$collection} structure",
    );
    $tree = mustBe(Tree::class, $structure->in('health'), "the {$collection} tree");
    $tree->tree($branches);
    $tree->save();
}

/** The body of a page that must answer 200. */
function clinicalPageHtml(string $address): string
{
    return mustBeString(get($address)->assertOk()->getContent(), $address);
}

beforeEach(function (): void {
    if (! Collection::findByHandle('clinical_locations')?->mount()) {
        ContentSubmodule::reportMissing('the clinical landing pages');
    }

    app()->instance(DeletedEntryRedirectCapture::class, new NullDeletedEntryRedirectCapture);
    withoutVite();

    // The test base starts from blank trees, where every page reads `/`. The addresses under
    // test come from the stored one.
    $pages = mustBeArray(YAML::file(base_path('content/trees/collections/health/pages.yaml'))->parse(), 'the stored pages tree');
    /** @var list<array<string, mixed>> $branches */
    $branches = mustBeArray($pages['tree'] ?? null, 'the branches of the stored pages tree');
    placeClinicalListEntries('pages', $branches);
});

it('lists the entries of each clinical collection on the page it is mounted on', function (string $collection, string $address): void {
    $id = saveClinicalListEntry($collection, 'sickbay', 'Sickbay');

    if ($collection !== 'clinical_resources') {
        placeClinicalListEntries($collection, [['entry' => $id]]);
    }

    // The list links the entry, and the entry answers there
    expect(clinicalPageHtml($address))->toContain("{$address}/sickbay/\"")
        ->and(clinicalPageHtml("{$address}/sickbay"))->toContain('Sickbay');
})->with([
    'areas of expertise' => ['clinical_expertise', '/health/expertise'],
    'locations' => ['clinical_locations', '/health/location'],
    'clinical resources' => ['clinical_resources', '/health/clinical-resource'],
]);

it('lists a provider in the directory, at the address it has in WordPress', function (): void {
    $location = saveClinicalListEntry('clinical_locations', 'sickbay', 'Sickbay');
    $provider = [
        'searchable' => true,
        'uams_worker_query' => true,
        'uams_worker_subtype' => 'employee',
        'uams_employee_subtype' => 'regular',
        'trainee_type' => 'none',
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'clinical_locations' => [$location],
    ];
    saveClinicalListEntry('people', 'leonard-mccoy', 'Leonard McCoy', [...$provider, 'credentials' => ['m-d']]);
    // No credential, so no provider profile
    saveClinicalListEntry('people', 'spock', 'Spock', $provider);

    // `uams-web/aether-people` joins a profile's address by hand, so it has no trailing slash
    expect(clinicalPageHtml('/health/provider'))->toContain('href="/health/provider/leonard-mccoy"')
        ->not->toContain('/spock"')
        ->toContain('<link rel="canonical" href="'.url('/health/provider').'/">')
        ->and(clinicalPageHtml('/health/provider/leonard-mccoy'))->toContain('Leonard McCoy');
});

it('answers for a location inside another one below the list', function (): void {
    $clinic = saveClinicalListEntry('clinical_locations', 'enterprise', 'Enterprise Clinic');
    $inside = saveClinicalListEntry('clinical_locations', 'sickbay', 'Sickbay');
    placeClinicalListEntries('clinical_locations', [['entry' => $clinic, 'children' => [['entry' => $inside]]]]);

    expect(clinicalPageHtml('/health/location/enterprise'))->toContain('Enterprise Clinic')
        ->and(clinicalPageHtml('/health/location/enterprise/sickbay'))
        ->toContain('<link rel="canonical" href="'.url('/health/location/enterprise/sickbay').'/">');
});

it('keeps the address of the location list on later pages', function (): void {
    // One more location than a page of the list holds. A console run swaps in the `statamic/ssg`
    // paginator, which writes the page number into the path; a request writes `?page=2`.
    $branches = [];

    foreach (range(1, 13) as $number) {
        $branches[] = ['entry' => saveClinicalListEntry('clinical_locations', "deck-{$number}", sprintf('Deck %02d Clinic', $number))];
    }

    placeClinicalListEntries('clinical_locations', $branches);

    expect(clinicalPageHtml('/health/location'))->toMatch('#href="/health/location/(\?page=2|page/2/)"[^>]*rel="next"#')
        ->toContain('action="/health/location/"')
        ->not->toContain('Deck 13 Clinic')
        ->and(clinicalPageHtml('/health/location?page=2'))->toContain('Deck 13 Clinic')
        ->toContain('<link rel="canonical" href="'.url('/health/location').'/?page=2">');
});

it('no longer answers at the earlier addresses', function (): void {
    get('/health/providers')->assertNotFound();
    get('/health/locations')->assertNotFound();
    get('/health/resources')->assertNotFound();
});

it('redirects the WordPress address of a location and a clinical resource to its page', function (string $collection, string $path): void {
    $id = saveClinicalListEntry($collection, 'sickbay', 'Sickbay');

    if ($collection === 'clinical_locations') {
        placeClinicalListEntries($collection, [['entry' => $id]]);
    }

    $entry = mustBe(EntryInstance::class, Entry::find($id), 'the entry');
    $entry->set('original_wordpress_url', "https://uamshealth.com/{$path}/sickbay/");
    $entry->saveQuietly();

    $targets = [];

    foreach (app(MigrationRedirectGenerator::class)->planEntryRedirects() as $redirect) {
        $targets[$redirect->source] = $redirect->target;
    }

    expect($targets["/{$path}/sickbay"] ?? null)->toBe("/health/{$path}/sickbay");
})->with([
    'a location' => ['clinical_locations', 'location'],
    'a clinical resource' => ['clinical_resources', 'clinical-resource'],
]);
