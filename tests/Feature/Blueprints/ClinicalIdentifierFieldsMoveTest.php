<?php

declare(strict_types=1);

use Statamic\Facades\Blink;
use Statamic\Facades\Fieldset;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/**
 * #1876: `aether-clinical` v0.6.0 serves the 7 identifier fields and the
 * hours-rule `days` field that only clinical blueprints use, under unchanged
 * handles, so the site deletes its copies. The site's `uamsweb_schema`
 * fieldset, the only site reference to any of them, reads `rxcui` from the
 * add-on. `days` was the last field in the site's hours-rule fieldset (#1875
 * moved the other three to `aether-shared`), so that fieldset is deleted.
 *
 * @command php artisan test --compact tests/Feature/Blueprints/ClinicalIdentifierFieldsMoveTest.php
 */

// Fieldset::find() Blink-caches resolved definitions; flush so a cached copy
// cannot answer for the files on disk.
beforeEach(fn () => Blink::flush());

/**
 * The fields the add-on serves, keyed by the fieldset they belong to.
 *
 * @return array<string, list<string>>
 */
function clinicalIdentifierMovedFields(): array
{
    return [
        'uamsweb_common_identifiers' => [
            'cms_specialty_code',
            'onet_soc_occupation_code',
            'ahaid',
            'va_substation_id',
            'rxcui',
            'health_care_provider_taxonomy_code',
            'isco_08_code',
        ],
        'uamsweb_common_fad_hours_rule' => ['days'],
    ];
}

/**
 * Every `field:` string reference anywhere in a parsed YAML tree.
 *
 * @param  array<mixed>  $node
 * @return list<string>
 */
function clinicalIdentifierFieldReferences(array $node): array
{
    $found = [];

    foreach ($node as $key => $value) {
        if ($key === 'field' && \is_string($value)) {
            $found[] = $value;
        } elseif (\is_array($value)) {
            array_push($found, ...clinicalIdentifierFieldReferences($value));
        }
    }

    return $found;
}

it('no longer defines the moved fields in the site fieldsets', function (string $fieldset, string $handle): void {
    // Read the file, not Fieldset::find(): a fieldset the move left empty is deleted.
    $path = resource_path("fieldsets/{$fieldset}.yaml");
    $parsed = is_file($path) ? Yaml::parseFile($path) : [];
    $fields = \is_array($parsed) && \is_array($parsed['fields'] ?? null) ? $parsed['fields'] : [];

    expect(collect($fields)->pluck('handle')->all())->not->toContain($handle);
})->with(function (): array {
    $rows = [];

    foreach (clinicalIdentifierMovedFields() as $fieldset => $handles) {
        foreach ($handles as $handle) {
            $rows["{$fieldset}.{$handle}"] = [$fieldset, $handle];
        }
    }

    return $rows;
})->coversNothing();

it('keeps the fields the site still owns in those fieldsets', function (string $fieldset, string $handle): void {
    /** @var Statamic\Fields\Fieldset $resolved */
    $resolved = Fieldset::find($fieldset);

    expect($resolved->fields()->all()->keys()->all())->toContain($handle);
})->with([
    'identifiers epic_ser_id' => ['uamsweb_common_identifiers', 'epic_ser_id'],
    'identifiers pmid' => ['uamsweb_common_identifiers', 'pmid'],
    'identifiers workday_universal_id' => ['uamsweb_common_identifiers', 'workday_universal_id'],
])->coversNothing();

it('deletes the site hours-rule fieldset the move left empty', function (): void {
    // #1875 moved its other three fields to `aether-shared`; `days` was the last.
    expect(resource_path('fieldsets/uamsweb_common_fad_hours_rule.yaml'))->not->toBeFile();
})->coversNothing();

it('serves each moved field from the add-on namespace', function (string $fieldset, string $handle): void {
    $resolved = Fieldset::find("aether-clinical::{$fieldset}");

    expect($resolved)->not->toBeNull();

    /** @var Statamic\Fields\Fieldset $resolved */
    expect($resolved->fields()->all()->keys()->all())->toContain($handle);
})->with(function (): array {
    $rows = [];

    foreach (clinicalIdentifierMovedFields() as $fieldset => $handles) {
        foreach ($handles as $handle) {
            $rows["{$fieldset}.{$handle}"] = [$fieldset, $handle];
        }
    }

    return $rows;
})->coversNothing();

it('reads rxcui in the schema fieldset from the add-on', function (): void {
    $schema = Yaml::parseFile(resource_path('fieldsets/uamsweb_schema.yaml'));

    if (! \is_array($schema)) {
        throw new RuntimeException('`uamsweb_schema.yaml` did not parse to a mapping.');
    }

    $references = clinicalIdentifierFieldReferences($schema);

    expect($references)->toContain('aether-clinical::uamsweb_common_identifiers.rxcui')
        ->and($references)->not->toContain('uamsweb_common_identifiers.rxcui');
})->coversNothing();

it('references none of the moved fields by the site namespace', function (): void {
    $bare = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path(), FilesystemIterator::SKIP_DOTS));
    $scanned = 0;

    foreach ($files as $file) {
        /** @var SplFileInfo $file */
        if ($file->getExtension() !== 'yaml') {
            continue;
        }

        $parsed = Yaml::parseFile($file->getPathname());

        if (! \is_array($parsed)) {
            continue;
        }

        $scanned++;

        foreach (clinicalIdentifierFieldReferences($parsed) as $reference) {
            foreach (clinicalIdentifierMovedFields() as $fieldset => $handles) {
                foreach ($handles as $handle) {
                    if ($reference === "{$fieldset}.{$handle}") {
                        $bare[] = $file->getFilename().': '.$reference;
                    }
                }
            }
        }
    }

    expect($scanned)->toBeGreaterThan(0)
        ->and($bare)->toBe([]);
})->coversNothing();
