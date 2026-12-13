<?php

declare(strict_types=1);

use App\Tags\SchemaMedicalCodes;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Facades\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * #2062: the medical code rows entered on a condition, an area of expertise and a clinical
 * service reach each entity node's `code` property as `MedicalCode` values.
 *
 * Builds each entity node for an in-memory entry (no content saved) from the schema_objects
 * templates in `content/`, which set `code` from the `schema_medical_codes` tag. The tag's
 * own cases are in Tags/SchemaMedicalCodesTest.
 *
 * @command php artisan test --compact tests/Feature/SchemaJsonLdClinicalMedicalCodeTest.php
 */
uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaMedicalCodes::class);

beforeEach(function (): void {
    useProductionJsonLdFragmentCacheRegime();
    app()->instance('request', Request::create('http://uams-statamic.test/', 'GET'));
});

/**
 * Build the entity node of an in-memory clinical entry carrying the given code rows.
 *
 * @param  array<int, array<string, mixed>>  $rows
 * @return array<string, mixed>|null
 */
function buildMedicalCodeEntityNode(string $collection, string $blueprint, string $nodeId, string $field, array $rows): ?array
{
    $title = 'Fixture '.$collection;

    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->collection($collection);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->blueprint($blueprint);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->locale('health');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->id('fixture-codes-'.$collection);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->slug(Str::slug($title));
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->data(array_filter(['title' => $title, $field => $rows]));

    return app(SchemaOutputService::class)->buildStandaloneSchemaObjectNode($nodeId, $entry);
}

/**
 * The three clinical entity templates: collection, blueprint, entity node id and the
 * blueprint's handle for the medical code replicator.
 *
 * @return array<string, array{string, string, string, string}>
 */
function clinicalMedicalCodeTargets(): array
{
    return [
        'condition' => ['clinical_conditions', 'clinical_condition', 'eb185cba-9b3d-4592-88bf-bfc39f60518a', 'schema_code'],
        'area of expertise' => ['clinical_expertise', 'clinical_expertise', '351f89ed-5148-43e2-bf93-c6025fcc789e', 'schema_medical_code'],
        'clinical service' => ['clinical_services', 'clinical_service', '14420a0e-c07a-4e17-8be5-000000001442', 'schema_code'],
    ];
}

it('outputs one MedicalCode per code row under code', function (string $collection, string $blueprint, string $nodeId, string $field): void {
    $node = buildMedicalCodeEntityNode($collection, $blueprint, $nodeId, $field, [
        [
            'id' => 'row1',
            'type' => 'new_set',
            'enabled' => true,
            'codingsystem' => 'ICD-10-CM-code',
            'codevalue' => 'E11',
            'name' => 'Type 2 diabetes mellitus',
            'url' => 'https://icd10cmtool.cdc.gov/?fy=FY2026&query=E11',
        ],
        [
            'id' => 'row2',
            'type' => 'new_set',
            'enabled' => true,
            'codingsystem' => 'MeSH-descriptor-ID',
            'codevalue' => 'D003924',
            'name' => '',
            'url' => null,
        ],
    ]);

    expect($node)->toBeArray()
        ->and($node['code'] ?? null)->toBe([
            [
                '@type' => 'MedicalCode',
                'codingSystem' => 'ICD-10-CM',
                'codeValue' => 'E11',
                'name' => 'Type 2 diabetes mellitus',
                'url' => 'https://icd10cmtool.cdc.gov/?fy=FY2026&query=E11',
            ],
            ['@type' => 'MedicalCode', 'codingSystem' => 'MeSH', 'codeValue' => 'D003924'],
        ]);
})->with(clinicalMedicalCodeTargets());

it('outputs no code property for an entry with no code rows', function (string $collection, string $blueprint, string $nodeId, string $field): void {
    $node = buildMedicalCodeEntityNode($collection, $blueprint, $nodeId, $field, []);

    expect($node)->toBeArray()
        ->and($node)->not->toHaveKey('code');
})->with(clinicalMedicalCodeTargets());

it('outputs no code property when every code row is empty', function (string $collection, string $blueprint, string $nodeId, string $field): void {
    $node = buildMedicalCodeEntityNode($collection, $blueprint, $nodeId, $field, [
        ['id' => 'row1', 'type' => 'new_set', 'enabled' => true, 'codingsystem' => null, 'codevalue' => '', 'name' => '', 'url' => null],
    ]);

    expect($node)->toBeArray()
        ->and($node)->not->toHaveKey('code');
})->with(clinicalMedicalCodeTargets());
