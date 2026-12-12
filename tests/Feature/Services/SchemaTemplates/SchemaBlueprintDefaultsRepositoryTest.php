<?php

declare(strict_types=1);

use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\YAML;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaBlueprintDefaultsRepository;

uses(StacheIsolatedTestCase::class);

/**
 * `SchemaBlueprintDefaultsRepository` reads and writes a blueprint's Schema Templates
 * defaults in its collection's or taxonomy's `inject` cascade, under
 * `schema_templates.blueprint_defaults.<blueprint>` (#255 coverage batch 12).
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaBlueprintDefaultsRepositoryTest.php
 */

/**
 * Save a collection or taxonomy with the given `inject` cascade.
 *
 * @param  array<mixed>  $cascade
 */
function schemaBlueprintDefaultsSection(string $type, string $handle, array $cascade): Statamic\Entries\Collection|Statamic\Taxonomies\Taxonomy
{
    $section = $type === 'taxonomy'
        ? mustBe(Statamic\Taxonomies\Taxonomy::class, Taxonomy::make($handle), 'the taxonomy')
        : Collection::make($handle);
    $section->cascade($cascade);
    $section->save();

    return $section;
}

/**
 * The `inject` block the section's YAML file holds on disk.
 */
function schemaBlueprintDefaultsOnDisk(Statamic\Entries\Collection|Statamic\Taxonomies\Taxonomy $section): mixed
{
    return YAML::file($section->path())->parse()['inject'] ?? null;
}

it('reads a blueprint\'s defaults from a collection or a taxonomy', function (string $type): void {
    schemaBlueprintDefaultsSection($type, 'blueprint_defaults_probe', ['schema_templates' => ['blueprint_defaults' => [
        'article' => ['enabled' => 'yes', 'inherit_template' => true],
        'other' => ['enabled' => 'no'],
    ]]]);

    expect((new SchemaBlueprintDefaultsRepository)->get('blueprint_defaults_probe', 'article', $type))
        ->toBe(['enabled' => 'yes', 'inherit_template' => true]);
})->with(['collection', 'taxonomy']);

it('saves a blueprint\'s defaults, dropping null and empty values and keeping the rest of the cascade', function (string $type): void {
    $section = schemaBlueprintDefaultsSection($type, 'blueprint_defaults_put', [
        'seo' => ['title' => 'kept'],
        'schema_templates' => ['site_flag' => true, 'blueprint_defaults' => ['other' => ['enabled' => 'no']]],
    ]);

    (new SchemaBlueprintDefaultsRepository)->put('blueprint_defaults_put', 'article', $type, [
        'enabled' => 'yes',
        'inherit_template' => false,
        'parameter' => '',
        'template' => null,
    ]);

    expect(schemaBlueprintDefaultsOnDisk($section))->toBe([
        'seo' => ['title' => 'kept'],
        'schema_templates' => ['site_flag' => true, 'blueprint_defaults' => [
            'other' => ['enabled' => 'no'],
            'article' => ['enabled' => 'yes', 'inherit_template' => false],
        ]],
    ]);
})->with(['collection', 'taxonomy']);
