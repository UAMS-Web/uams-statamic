<?php

declare(strict_types=1);

use App\Tags\SchemaHospitalAffiliations;
use Illuminate\Http\Request;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Fields\Value;
use Statamic\Taxonomies\Term as TermInstance;
use Tests\Support\SchemaFixtureStacheTestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * A provider's hospital affiliations as `hospitalAffiliation` in the provider's JSON-LD
 * (UAMS-Web/uams-statamic#2670).
 *
 * Renders the person schema template, the one a provider's page uses, over {@see SchemaFixtureStacheTestCase}'s
 * Star-Trek graph, whose Stache is a throwaway copy, so the hospitals and locations
 * saved here stay disposable.
 *
 * @command  php artisan test --compact tests/Feature/SchemaJsonLdProviderHospitalAffiliationTest.php
 */
uses(SchemaFixtureStacheTestCase::class);

covers(SchemaHospitalAffiliations::class);

/** The person template of every `people` page. */
const HOSPITAL_LD_PERSON_TEMPLATE = '430ada55-4f2e-4dab-907f-4d51fbbe26bc';

/** Leonard McCoy, in the fixture graph. */
const HOSPITAL_LD_PROVIDER = 'aaaa1111-0000-4000-8000-000000000003';

/** A `MedicalOrganization` schema object in the fixture graph. */
const HOSPITAL_LD_SCHEMA_OBJECT = '2f3a8c61-9e07-4b25-bd14-5a6c7e8f9012';

beforeEach(function (): void {
    useProductionJsonLdFragmentCacheRegime();
    app()->instance('request', Request::create('http://uams-statamic.test/', 'GET'));

    /** @var Statamic\Taxonomies\Taxonomy $hospitals */
    $hospitals = Taxonomy::make('affiliations_hospital');
    $hospitals->sites(['default']);
    $hospitals->save();

    /** @var Statamic\Entries\Collection $locations */
    $locations = Collection::make('clinical_locations');
    $locations->sites(['default']);
    $locations->routes('/locations/{slug}');
    $locations->save();
});

/**
 * Save a hospital term, titled so that the title can never pass for a name.
 *
 * @param  array<string, mixed>  $data
 */
function hospitalLdTerm(string $slug, array $data): TermInstance
{
    /** @var TermInstance $term */
    $term = Term::make($slug);
    $term->taxonomy('affiliations_hospital');
    $term->dataForLocale('default', ['title' => 'Control Panel title', ...$data]);
    $term->save();

    return $term;
}

/**
 * Save a location profile and return its id.
 *
 * @param  array<string, mixed>  $data
 */
function hospitalLdLocation(string $slug, array $data, bool $published = true): string
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->collection('clinical_locations');
    $entry->id('location-'.$slug);
    $entry->slug($slug);
    $entry->published($published);
    $entry->data($data);
    $entry->saveQuietly();

    return 'location-'.$slug;
}

/**
 * The provider's node, with the given hospitals chosen.
 *
 * @param  list<string>|null  $slugs
 * @return array<string, mixed>
 */
function hospitalLdProviderNode(?array $slugs, bool $clinical = true): array
{
    /** @var EntryInstance $provider */
    $provider = Entry::find(HOSPITAL_LD_PROVIDER);

    $provider->set('clinical_role_query', $clinical);

    if ($slugs !== null) {
        $provider->set('clinical_hospital_affiliation', $slugs);
    }

    $provider->saveQuietly();

    $node = app(SchemaOutputService::class)->buildStandaloneSchemaObjectNode(HOSPITAL_LD_PERSON_TEMPLATE, $provider);
    Assert::assertIsArray($node, 'Expected a node from the person template.');

    // The template itself rendered, so a missing property is not a missing node
    expect($node['@type'])->toContain('Person');

    return $node;
}

/**
 * The tag's output for a value handed to it directly.
 */
function hospitalLdTag(mixed $hospitals): string
{
    return trim((string) Antlers::parse(
        '{{ schema_hospital_affiliations :hospitals="hospitals" }}',
        ['hospitals' => $hospitals],
        true
    ));
}

it('emits one value per hospital, in the order chosen', function (): void {
    hospitalLdTerm('starfleet-medical', ['name' => 'Starfleet Medical']);
    hospitalLdTerm('vulcan-medical', ['name' => 'Vulcan Medical Institute']);

    expect(hospitalLdProviderNode(['vulcan-medical', 'starfleet-medical'])['hospitalAffiliation'])->toBe([
        ['@type' => 'https://schema.org/Hospital', 'name' => 'Vulcan Medical Institute'],
        ['@type' => 'https://schema.org/Hospital', 'name' => 'Starfleet Medical'],
    ]);
});

it('names a hospital from its location profile, with the address of that profile', function (): void {
    $id = hospitalLdLocation('sickbay', ['title' => 'Sickbay']);
    hospitalLdTerm('sickbay-hospital', ['associated_location_profile' => $id]);

    $value = mustBeArray(hospitalLdProviderNode(['sickbay-hospital'])['hospitalAffiliation'], 'the hospital');

    expect($value)->toMatchArray(['@type' => 'https://schema.org/Hospital', 'name' => 'Sickbay']);
    expect($value['url'])->toStartWith('http')->toEndWith('/locations/sickbay');
});

it('gives the address of the location\'s own website where it has one', function (): void {
    $id = hospitalLdLocation('sickbay', ['title' => 'Sickbay', 'external_website_url' => 'https://sickbay.example.test/']);
    $term = hospitalLdTerm('sickbay-hospital', ['associated_location_profile' => [$id]]);

    expect(json_decode(hospitalLdTag($term), true))->toBe([
        ['@type' => 'https://schema.org/Hospital', 'name' => 'Sickbay', 'url' => 'https://sickbay.example.test/'],
    ]);
});

it('takes the location profile before a schema object or a name left on the term', function (): void {
    $id = hospitalLdLocation('sickbay', ['title' => 'Sickbay']);
    $term = hospitalLdTerm('sickbay-hospital', [
        'associated_location_profile' => $id,
        'schema_object' => HOSPITAL_LD_SCHEMA_OBJECT,
        'name' => 'An older name',
    ]);

    $values = mustBeArray(json_decode(hospitalLdTag($term), true), 'the hospitals');

    expect($values)->toHaveCount(1)
        ->and($values[0])->toMatchArray(['name' => 'Sickbay']);
});

it('emits a hospital with a schema object as that object', function (): void {
    hospitalLdTerm('childrens', ['schema_object' => HOSPITAL_LD_SCHEMA_OBJECT, 'name' => 'An older name']);

    $value = mustBeArray(hospitalLdProviderNode(['childrens'])['hospitalAffiliation'], 'the hospital');

    expect($value['@id'])->toContain(HOSPITAL_LD_SCHEMA_OBJECT);
    expect($value['name'])->toBe("Arkansas Children's");
});

it('emits nothing for a hospital with only a Control Panel title', function (): void {
    hospitalLdTerm('untitled', ['name' => '  ']);

    expect(hospitalLdProviderNode(['untitled']))->not->toHaveKey('hospitalAffiliation');
});

it('passes over a location visitors cannot open, or one with no title', function (array $data, bool $published): void {
    /** @var array<string, mixed> $data */
    $id = hospitalLdLocation('sickbay', $data, $published);
    hospitalLdTerm('sickbay-hospital', ['associated_location_profile' => $id]);
    $named = hospitalLdTerm('named-hospital', ['associated_location_profile' => $id, 'name' => 'Starfleet Medical']);

    expect(hospitalLdProviderNode(['sickbay-hospital']))->not->toHaveKey('hospitalAffiliation');
    expect(json_decode(hospitalLdTag($named), true))
        ->toBe([['@type' => 'https://schema.org/Hospital', 'name' => 'Starfleet Medical']]);
})->with([
    'a draft' => [['title' => 'Sickbay'], false],
    'no title' => [[], true],
]);

it('passes over a location or schema object that no longer exists', function (): void {
    $term = hospitalLdTerm('gone', [
        'associated_location_profile' => 'no-such-location',
        'schema_object' => 'no-such-object',
        'name' => 'Starfleet Medical',
    ]);

    expect(json_decode(hospitalLdTag($term), true))
        ->toBe([['@type' => 'https://schema.org/Hospital', 'name' => 'Starfleet Medical']]);
});

it('carries no hospitalAffiliation for a provider without one', function (?array $slugs): void {
    /** @var list<string>|null $slugs */
    expect(hospitalLdProviderNode($slugs))->not->toHaveKey('hospitalAffiliation');
})->with(['never set' => [null], 'emptied' => [[]]]);

it('carries no hospitalAffiliation for a person without a clinical role', function (): void {
    hospitalLdTerm('starfleet-medical', ['name' => 'Starfleet Medical']);

    expect(hospitalLdProviderNode(['starfleet-medical'], clinical: false))->not->toHaveKey('hospitalAffiliation');
});

it('reads the field as an augmented value, a query or a list', function (): void {
    $term = hospitalLdTerm('starfleet-medical', ['name' => 'Starfleet <b>Medical</b> / Zoë']);
    $expected = '[{"@type":"https://schema.org/Hospital","name":"Starfleet Medical / Zoë"}]';

    expect(hospitalLdTag(new Value($term)))->toBe($expected);
    expect(hospitalLdTag(Term::query()->where('taxonomy', 'affiliations_hospital')))->toBe($expected);
    expect(hospitalLdTag([$term->in('default'), 'not a term', null]))->toBe($expected);
});

it('emits nothing for a value that holds no term', function (mixed $hospitals): void {
    expect(hospitalLdTag($hospitals))->toBe('');
})->with([null, '', 'starfleet-medical', [[]]]);

it('emits nothing when a name cannot be encoded', function (): void {
    /** @var TermInstance $term */
    $term = Term::make('broken');
    $term->taxonomy('affiliations_hospital');
    $term->dataForLocale('default', ['name' => "Starfleet \xB1"]);

    expect(hospitalLdTag($term))->toBe('');
});
