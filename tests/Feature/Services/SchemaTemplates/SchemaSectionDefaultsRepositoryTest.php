<?php

declare(strict_types=1);

use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\YAML;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaSectionDefaultsRepository;

uses(StacheIsolatedTestCase::class);

/**
 * `SchemaSectionDefaultsRepository` reads and writes a collection's or taxonomy's own
 * Schema Templates defaults in its `inject` cascade, under
 * `schema_templates.section_defaults` (#255 coverage batch 12).
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaSectionDefaultsRepositoryTest.php
 */

/**
 * Save a collection or taxonomy with the given `inject` cascade.
 *
 * @param  array<mixed>  $cascade
 */
function schemaSectionDefaultsSection(string $type, string $handle, array $cascade): Statamic\Entries\Collection|Statamic\Taxonomies\Taxonomy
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
function schemaSectionDefaultsOnDisk(Statamic\Entries\Collection|Statamic\Taxonomies\Taxonomy $section): mixed
{
    return YAML::file($section->path())->parse()['inject'] ?? null;
}

it('reads a section\'s defaults from a collection or a taxonomy', function (string $type): void {
    schemaSectionDefaultsSection($type, 'section_defaults_probe', ['schema_templates' => [
        'section_defaults' => ['enabled' => 'yes', 'template' => 'article'],
        'blueprint_defaults' => ['article' => ['enabled' => 'no']],
    ]]);

    expect((new SchemaSectionDefaultsRepository)->get('section_defaults_probe', $type))
        ->toBe(['enabled' => 'yes', 'template' => 'article']);
})->with(['collection', 'taxonomy']);

it('saves a section\'s defaults, dropping null and empty values and keeping the rest of the cascade', function (string $type): void {
    $section = schemaSectionDefaultsSection($type, 'section_defaults_put', [
        'seo' => ['title' => 'kept'],
        'schema_templates' => ['blueprint_defaults' => ['article' => ['enabled' => 'no']], 'section_defaults' => ['enabled' => 'old']],
    ]);

    (new SchemaSectionDefaultsRepository)->put('section_defaults_put', $type, [
        'enabled' => 'yes',
        'inherit_template' => false,
        'template' => '',
        'parameter' => null,
    ]);

    expect(schemaSectionDefaultsOnDisk($section))->toBe([
        'seo' => ['title' => 'kept'],
        'schema_templates' => [
            'blueprint_defaults' => ['article' => ['enabled' => 'no']],
            'section_defaults' => ['enabled' => 'yes', 'inherit_template' => false],
        ],
    ]);
})->with(['collection', 'taxonomy']);
