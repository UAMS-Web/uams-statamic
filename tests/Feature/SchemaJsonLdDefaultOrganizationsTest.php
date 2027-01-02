<?php

declare(strict_types=1);

use App\Tags\SchemaDefaultOrganizations;
use Illuminate\Http\Request;
use PHPUnit\Framework\Assert;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Antlers;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Globals\Variables;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Tests\Support\SchemaFixtureStacheTestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * The default brand organizations of the Find-a-Doc settings in the JSON-LD of providers
 * and locations (UAMS-Web/uams-statamic#2668).
 *
 * Renders the live person, profile page and location schema templates over
 * {@see SchemaFixtureStacheTestCase}'s Star-Trek graph, whose Stache is a throwaway copy,
 * so what is saved here stays disposable.
 *
 * @command  php artisan test --compact tests/Feature/SchemaJsonLdDefaultOrganizationsTest.php
 */
uses(SchemaFixtureStacheTestCase::class);

covers(SchemaDefaultOrganizations::class);

/** The person template of every `people` page. */
const DEFAULT_ORG_LD_PERSON = '430ada55-4f2e-4dab-907f-4d51fbbe26bc';

/** The `ProfilePage` template of every `people` page. */
const DEFAULT_ORG_LD_PERSON_PAGE = 'aa0bc682-9511-4668-880c-08984f160b7b';

/** The location template without a subtype. */
const DEFAULT_ORG_LD_LOCATION = '0b9f1bee-6c0b-4ba5-9ddc-850794f08c8d';

/** The `MedicalWebPage` template of a location page. */
const DEFAULT_ORG_LD_LOCATION_PAGE = '3524c376-d801-4097-b7b9-e64db0849512';

/** Leonard McCoy, in the fixture graph. */
const DEFAULT_ORG_LD_PROVIDER = 'aaaa1111-0000-4000-8000-000000000003';

/** UAMS as a schema object, one of whose types, `LocalBusiness`, is a place. */
const DEFAULT_ORG_LD_UAMS = '58185f50-22a4-48e7-9575-b86a1fdffef9';

beforeEach(function (): void {
    useProductionJsonLdFragmentCacheRegime();
    app()->instance('request', Request::create('http://uams-statamic.test/', 'GET'));

    /** @var Statamic\Taxonomies\Taxonomy $taxonomy */
    $taxonomy = Taxonomy::make('membership_organizations');
    $taxonomy->sites(['default']);
    $taxonomy->save();

    foreach (['organizations' => [
        'schema_templates' => ['blueprint_defaults' => ['organization' => [
            'enabled' => 'inherit',
            'inherit_main_content_entry' => false,
            'main_content_entry' => 'bf9f4263-e3eb-4c45-ab9d-126f769eda38',
        ]]],
    ], 'clinical_locations' => []] as $handle => $inject) {
        /** @var Statamic\Entries\Collection $collection */
        $collection = Collection::make($handle);
        $collection->sites(['default']);
        $collection->cascade($inject);
        $collection->save();
    }

    // The location blueprint names it, and an isolated Stache starts without one
    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::make('images');
    $container->disk('images');
    $container->save();

    defaultOrgLdEntry('organizations', 'starfleet-medical', ['title' => 'Medical', 'name' => 'Starfleet Medical']);
    defaultOrgLdEntry('organizations', 'vulcan-academy', ['title' => 'Academy', 'name' => 'Vulcan Science Academy']);
    defaultOrgLdEntry('organizations', 'uams', ['title' => 'UAMS', 'schema_object' => [DEFAULT_ORG_LD_UAMS]]);
});

/**
 * Save an entry whose id is its slug.
 *
 * @param  array<string, mixed>  $data
 */
function defaultOrgLdEntry(string $collection, string $slug, array $data, bool $published = true): EntryInstance
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->collection($collection);
    $entry->blueprint(['organizations' => 'organization', 'clinical_locations' => 'location'][$collection]);
    $entry->id($slug);
    $entry->slug($slug);
    $entry->published($published);
    $entry->data($data);
    $entry->saveQuietly();

    return $entry;
}

/**
 * Save a schema object whose id is its handle, under a parent when one is given.
 *
 * @param  array<string, mixed>  $schema
 */
function defaultOrgLdSchemaObject(string $handle, array $schema, ?string $parent = null): void
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->collection('schema_objects');
    $entry->id($handle);
    $entry->slug($handle);
    $entry->published(true);
    $entry->data(['title' => $handle, 'schema' => [...$schema, 'properties' => []]]);
    $entry->saveQuietly();

    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::findByHandle('schema_objects');

    /** @var CollectionStructure $structure */
    $structure = $collection->structure();

    /** @var CollectionTree $tree */
    $tree = $structure->in('default');
    $parent === null ? $tree->append($entry) : $tree->appendTo($parent, $entry);
    $tree->save();
}

/**
 * Store the settings, keyed by the last part of their handles.
 *
 * @param  array<string, mixed>  $settings
 */
function defaultOrgLdSettings(array $settings): void
{
    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::make('uams_fad_settings');
    $set->sites(['default']);
    $set->save();

    /** @var Variables $variables */
    $variables = $set->in('default');

    foreach ($settings as $name => $value) {
        $variables->set('fad_default_brand_organization_'.$name, $value);
    }

    $variables->save();
}

/**
 * Build a template's node for the fixture provider, with the given data.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function defaultOrgLdProvider(string $template, array $data = []): array
{
    /** @var EntryInstance $provider */
    $provider = Entry::find(DEFAULT_ORG_LD_PROVIDER);

    foreach (['clinical_role_query' => true, ...$data] as $key => $value) {
        $provider->set($key, $value);
    }

    $provider->saveQuietly();

    return defaultOrgLdNode($template, $provider);
}

/**
 * Build a template's node for a location, with the given data.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function defaultOrgLdLocation(string $template, array $data = []): array
{
    return defaultOrgLdNode($template, defaultOrgLdEntry('clinical_locations', 'sickbay', ['title' => 'Sickbay', ...$data]));
}

/**
 * Build a template's node for an entry.
 *
 * @return array<string, mixed>
 */
function defaultOrgLdNode(string $template, EntryInstance $entry): array
{
    // An entry's template values are kept for the whole request, so each render needs its own
    app()->instance('request', Request::create('http://uams-statamic.test/', 'GET'));

    $node = app(SchemaOutputService::class)->buildStandaloneSchemaObjectNode($template, $entry);
    Assert::assertIsArray($node, 'Expected a node from the template.');
    expect($node)->toHaveKey('@type');

    return $node;
}

/**
 * The names of the organizations in a property, one or many, in order.
 *
 * @param  array<string, mixed>  $node
 * @return list<mixed>
 */
function defaultOrgLdNames(array $node, string $property): array
{
    $value = $node[$property] ?? [];
    Assert::assertIsArray($value);

    return array_column(array_is_list($value) ? $value : [$value], 'name');
}

/**
 * The tag's output outside a schema template.
 */
function defaultOrgLdTag(string $template): string
{
    return trim((string) Antlers::parse($template, [], true));
}

it('gives a provider the default brand and affiliations', function (): void {
    defaultOrgLdSettings(['clinical' => 'starfleet-medical', 'affiliation' => ['vulcan-academy', 'starfleet-medical']]);

    $node = defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON);

    expect(defaultOrgLdNames($node, 'brand'))->toBe(['Starfleet Medical']);
    expect(defaultOrgLdNames($node, 'affiliation'))->toBe(['Vulcan Science Academy', 'Starfleet Medical']);

    // Each has an id of its own, or a search engine would read them as one organization
    $affiliations = $node['affiliation'];
    Assert::assertIsArray($affiliations);
    $ids = array_column($affiliations, '@id');
    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toEndWith('#vulcan-academy')
        ->and($ids[1])->toEndWith('#starfleet-medical');
});

it('gives a provider page and a location page the default credit and copyright', function (string $template, Closure $build): void {
    defaultOrgLdSettings(['credit' => ['starfleet-medical', 'vulcan-academy'], 'copyright' => 'vulcan-academy']);

    /** @var array<string, mixed> $node */
    $node = $build($template);

    expect(defaultOrgLdNames($node, 'creator'))->toBe(['Starfleet Medical', 'Vulcan Science Academy']);
    expect($node)->toHaveKey('copyrightHolder');
    expect(json_encode($node['copyrightHolder']))->toContain('vulcan-academy');
})->with([
    'provider page' => [DEFAULT_ORG_LD_PERSON_PAGE, defaultOrgLdProvider(...)],
    'location page' => [DEFAULT_ORG_LD_LOCATION_PAGE, defaultOrgLdLocation(...)],
]);

it('gives a location the default brand', function (): void {
    defaultOrgLdSettings(['clinical' => 'starfleet-medical']);

    expect(defaultOrgLdNames(defaultOrgLdLocation(DEFAULT_ORG_LD_LOCATION), 'brand'))->toBe(['Starfleet Medical']);
});

it('names only an organization that is a place as where the page was created', function (string $template, Closure $build): void {
    defaultOrgLdSettings(['locationcreated' => ['starfleet-medical', 'uams']]);

    /** @var array<string, mixed> $node */
    $node = $build($template);
    $json = json_encode($node['locationCreated'] ?? null);

    expect($json)->toContain(DEFAULT_ORG_LD_UAMS)->not->toContain('Starfleet Medical');
})->with([
    'provider page' => [DEFAULT_ORG_LD_PERSON_PAGE, defaultOrgLdProvider(...)],
    'location page' => [DEFAULT_ORG_LD_LOCATION_PAGE, defaultOrgLdLocation(...)],
]);

it('leaves out where the page was created when no organization is a place', function (): void {
    defaultOrgLdSettings(['locationcreated' => ['starfleet-medical']]);

    expect(defaultOrgLdLocation(DEFAULT_ORG_LD_LOCATION_PAGE))->not->toHaveKey('locationCreated');
});

it('keeps a brand set on the location', function (): void {
    defaultOrgLdSettings(['clinical' => 'starfleet-medical']);

    $node = defaultOrgLdLocation(DEFAULT_ORG_LD_LOCATION, [
        'brand_organization_query' => true,
        'brand_organization' => 'vulcan-academy',
    ]);

    expect(defaultOrgLdNames($node, 'brand'))->toBe(['Vulcan Science Academy']);
});

it("keeps a provider's own memberships as the affiliations", function (): void {
    /** @var Statamic\Taxonomies\Term $term */
    $term = Term::make('trade-guild');
    $term->taxonomy('membership_organizations');
    $term->dataForLocale('default', ['title' => 'Guild', 'name' => 'Trade Guild']);
    $term->saveQuietly();

    $membership = ['member_of' => [
        ['id' => 'row1', 'organization' => 'trade-guild'],
    ]];
    $before = defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON, $membership)['affiliation'];

    defaultOrgLdSettings(['affiliation' => ['starfleet-medical']]);

    $after = defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON, $membership)['affiliation'];

    expect($after)->toBe($before);
    expect(json_encode($after))->toContain('Trade Guild')->not->toContain('Starfleet Medical');
});

it('leaves a person without a clinical role as they were', function (): void {
    $person = ['clinical_role_query' => false];
    $before = [defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON, $person), defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON_PAGE, $person)];

    defaultOrgLdSettings([
        'clinical' => 'starfleet-medical',
        'affiliation' => ['starfleet-medical'],
        'credit' => ['starfleet-medical'],
        'locationcreated' => ['uams'],
        'copyright' => 'starfleet-medical',
    ]);

    expect([defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON, $person), defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON_PAGE, $person)])
        ->toBe($before);
});

it("keeps the site's own values when the settings are empty", function (array $settings): void {
    // A person without a clinical role never reads the settings
    $person = ['clinical_role_query' => false];
    $affiliation = defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON, $person)['affiliation'];
    $page = defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON_PAGE, $person);

    /** @var array<string, mixed> $settings */
    defaultOrgLdSettings($settings);

    $provider = defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON);
    $providerPage = defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON_PAGE);
    $locationPage = defaultOrgLdLocation(DEFAULT_ORG_LD_LOCATION_PAGE);

    expect($provider)->not->toHaveKey('brand');
    expect($provider['affiliation'])->toBe($affiliation);
    expect($providerPage['creator'])->toBe($page['creator']);
    expect($locationPage['creator'])->toBe($page['creator']);
    expect($providerPage['copyrightHolder'] ?? null)->toBe($page['copyrightHolder'] ?? null);
    expect($locationPage['copyrightHolder'] ?? null)->toBe($page['copyrightHolder'] ?? null);
    expect($providerPage)->not->toHaveKey('locationCreated');
    expect($locationPage)->not->toHaveKey('locationCreated');
    expect(defaultOrgLdLocation(DEFAULT_ORG_LD_LOCATION))->not->toHaveKey('brand');
})->with([
    'never set' => [[]],
    'emptied' => [['clinical' => null, 'affiliation' => [], 'credit' => [], 'locationcreated' => [], 'copyright' => '']],
    'organizations that are gone' => [[
        'clinical' => 'gone', 'affiliation' => ['gone'], 'credit' => ['gone'], 'locationcreated' => ['gone'], 'copyright' => 'gone',
    ]],
]);

it('passes over an organization that is not published', function (): void {
    defaultOrgLdEntry('organizations', 'section-31', ['title' => 'Section 31', 'name' => 'Section 31'], published: false);
    defaultOrgLdSettings(['credit' => ['section-31', 'vulcan-academy'], 'clinical' => 'section-31']);

    expect(defaultOrgLdTag('{{ schema_default_organizations setting="credit" }}'))
        ->toContain('Vulcan Science Academy')
        ->not->toContain('Section 31');
    expect(defaultOrgLdTag('{{ schema_default_organizations setting="clinical" }}'))->toBe('');
});

it('falls back when an organization builds no node', function (): void {
    defaultOrgLdSchemaObject('without-type', ['type' => null]);
    defaultOrgLdEntry('organizations', 'nameless', ['title' => 'Nameless', 'schema_object' => ['without-type']]);
    defaultOrgLdSettings(['credit' => ['nameless']]);

    expect(defaultOrgLdTag('{{ schema_default_organizations setting="credit" }}own{{ /schema_default_organizations }}'))->toBe('own');
    expect(defaultOrgLdTag('{{ schema_default_organizations setting="credit" }}'))->toBe('');
});

it('reads only the type names as places', function (string|array $type, bool $isPlace): void {
    defaultOrgLdSchemaObject('outpost', ['type' => $type]);
    defaultOrgLdEntry('organizations', 'outpost-crew', ['title' => 'Crew', 'schema_object' => ['outpost']]);
    defaultOrgLdSettings(['locationcreated' => ['outpost-crew'], 'credit' => ['outpost-crew']]);

    // Its node builds either way, so only the place check can leave it out
    expect(defaultOrgLdTag('{{ schema_default_organizations setting="credit" }}'))->toContain('"@type"');
    expect(defaultOrgLdTag('{{ schema_default_organizations setting="locationcreated" }}') !== '')->toBe($isPlace);
})->with([
    'the Place type itself' => ['Place', true],
    'a type that is no place' => ['Organization', false],
    'a stored value that is not a name' => [['Organization', true], false],
]);

it('prints slashes and accented letters as they are', function (): void {
    defaultOrgLdEntry('organizations', 'joint-clinic', ['title' => 'Joint', 'name' => 'Voyager Café/Kitchen']);
    defaultOrgLdSettings(['credit' => ['joint-clinic']]);

    expect(defaultOrgLdTag('{{ schema_default_organizations setting="credit" }}'))->toContain('Voyager Café/Kitchen');
});

it('prints the content of the tag pair when a node is empty or cannot be encoded', function (string $organization): void {
    $service = Mockery::mock(SchemaOutputService::class);
    $service->allows('buildSchemaTemplateNodeJsonForTag')->andReturn('[]');
    $service->allows('buildStandaloneSchemaObjectNode')->andReturn(['name' => "\xB1"]);
    app()->instance(SchemaOutputService::class, $service);

    defaultOrgLdSettings(['credit' => [$organization]]);

    expect(defaultOrgLdTag('{{ schema_default_organizations setting="credit" }}own{{ /schema_default_organizations }}'))->toBe('own');
})->with([
    'an empty node from a schema object' => 'uams',
    'a node that is not valid UTF-8' => 'starfleet-medical',
]);

it('reads a place type that the schema object takes from its parent', function (): void {
    defaultOrgLdSchemaObject('outpost', ['type' => 'Hospital']);
    defaultOrgLdSchemaObject('outpost-ward', ['type' => null], parent: 'outpost');
    defaultOrgLdEntry('organizations', 'ward', ['title' => 'Ward', 'schema_object' => ['outpost-ward']]);
    defaultOrgLdSettings(['locationcreated' => ['ward']]);

    expect(defaultOrgLdTag('{{ schema_default_organizations setting="locationcreated" }}'))->toContain('Hospital');
});

it('prints where a page was created from the entry only for a clinical person', function (): void {
    $place = defaultOrgLdEntry('organizations', 'deep-space-nine', ['title' => 'Station', 'schema_object' => [DEFAULT_ORG_LD_UAMS]]);
    $data = ['geographic_location' => [$place->id()]];

    expect(defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON_PAGE, [...$data, 'clinical_role_query' => false]))->not->toHaveKey('locationCreated');
    expect(json_encode(defaultOrgLdProvider(DEFAULT_ORG_LD_PERSON_PAGE, $data)['locationCreated'] ?? null))->toContain(DEFAULT_ORG_LD_UAMS);
});

it('builds the JSON-LD again after an organization is saved', function (): void {
    $cache = app(SchemaJsonLdOutputCache::class);
    $before = $cache->currentBust();

    /** @var EntryInstance $organization */
    $organization = Entry::find('starfleet-medical');
    $organization->set('name', 'Starfleet Medical Command');
    $organization->save();

    expect($cache->currentBust())->not->toBe($before);
});

it('prints the content of a tag pair only when the setting gives nothing', function (): void {
    defaultOrgLdSettings(['credit' => ['starfleet-medical']]);

    expect(defaultOrgLdTag('{{ schema_default_organizations setting="credit" }}own{{ /schema_default_organizations }}'))
        ->toContain('Starfleet Medical')
        ->not->toContain('own');
    expect(defaultOrgLdTag('{{ schema_default_organizations setting="copyright" }}own{{ /schema_default_organizations }}'))->toBe('own');
    expect(defaultOrgLdTag('{{ schema_default_organizations }}'))->toBe('');
});
