<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * UAMS-Web/uams-statamic#2289: a term's CIP code reaches its `DefinedTerm` node as an
 * `identifier` `PropertyValue`, in each of the seven taxonomies that ask for one, and
 * only when the term's editor answered yes and entered a code.
 *
 * Builds each taxonomy's term node for an in-memory term (no content saved) from the
 * schema_objects templates in `content/`. The six specialty objects inherit the
 * property from Specialty Term Base (`945499ea…`); the fields of study object
 * (`684d7210…`) carries its own copy.
 *
 * @command  php artisan test --compact tests/Feature/SchemaJsonLdTermCipCodeTest.php
 */
uses(TestCase::class);

beforeEach(function (): void {
    useProductionJsonLdFragmentCacheRegime();
    app()->instance('request', Request::create('http://uams-statamic.test/', 'GET'));
});

/**
 * Each taxonomy and the schema object its terms are rendered with, as the Person /
 * ContactPoint type base's `knowsAbout` maps them.
 *
 * @return array<string, array{string, string}>
 */
function termCipCodeTaxonomies(): array
{
    return [
        'fields_of_study' => ['fields_of_study', '684d7210-aca0-44ba-b6ef-dcd0803c7e2a'],
        'specialties_acgme' => ['specialties_acgme', 'c51819d6-a933-4b7e-b0c4-2f73a4070ddf'],
        'specialties_aoa' => ['specialties_aoa', '826c23bb-ac5e-4d93-9bc8-f8ea586f6020'],
        'specialties_non_accredited' => ['specialties_non_accredited', 'd042e988-ce8b-41ad-bd0c-ac07e079642a'],
        'research_specialties_acgme' => ['research_specialties_acgme', 'bd2a6a52-dea5-47c1-84b1-5eea55c0619d'],
        'research_specialties_non_accredited' => ['research_specialties_non_accredited', 'c96b3cd8-bf21-4abd-9740-c3656c17b431'],
        'other_specialties' => ['other_specialties', '945499ea-b33d-43cc-b1f6-3a17e1bbacd7'],
    ];
}

/**
 * Build the term node of an in-memory term in a taxonomy, carrying the given data.
 *
 * @param  array<array-key, mixed>  $data
 * @return array<mixed>
 */
function termCipCodeNode(string $taxonomy, string $nodeId, array $data): array
{
    $term = mustBe(TaxonomyTerm::class, Term::make(), 'an in-memory term');
    $term->taxonomy($taxonomy);
    $term->slug('fixture-cip-term');
    $term->dataForLocale('default', ['title' => 'Fixture CIP Term', ...$data]);

    // The localized term carries the data, as the Control Panel and the front end read it
    $localized = mustBe(LocalizedTerm::class, $term->in('default'), 'the localized term');

    return mustBeArray(
        app(SchemaOutputService::class)->buildStandaloneSchemaObjectNode($nodeId, $localized),
        "the {$taxonomy} term node"
    );
}

it('outputs the CIP code as an identifier when the term has one', function (string $taxonomy, string $nodeId): void {
    $node = termCipCodeNode($taxonomy, $nodeId, ['cip_code_query' => true, 'cip_code' => '51.1201']);

    expect($node['@type'] ?? null)->toBe('DefinedTerm')
        ->and($node['name'] ?? null)->toBe('Fixture CIP Term')
        ->and($node['identifier'] ?? null)->toBe([
            '@type' => 'PropertyValue',
            'propertyID' => 'https://www.wikidata.org/wiki/Q5128393',
            'name' => 'Classification of Instructional Programs',
            'value' => '51.1201',
        ]);
})->with(termCipCodeTaxonomies())->coversNothing();

it('outputs no identifier when the term has no CIP code', function (string $taxonomy, string $nodeId, array $data): void {
    $node = termCipCodeNode($taxonomy, $nodeId, $data);

    // The name proves the term's data reached the node, so the missing identifier is the answer
    expect($node['name'] ?? null)->toBe('Fixture CIP Term')
        ->and($node)->not->toHaveKey('identifier');
})->with(termCipCodeTaxonomies())->with([
    'answered no' => [['cip_code_query' => false]],
    'answered no, with a stale code' => [['cip_code_query' => false, 'cip_code' => '51.1201']],
    'unanswered' => [[]],
    'answered yes, no code' => [['cip_code_query' => true, 'cip_code' => null]],
])->coversNothing();
