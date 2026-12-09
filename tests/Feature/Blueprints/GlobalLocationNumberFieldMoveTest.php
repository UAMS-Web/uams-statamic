<?php

declare(strict_types=1);

use Statamic\Facades\Blink;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Field;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/**
 * #1878: `aether-campus` v0.2.3 serves `uamsweb_common_identifiers.globallocationnumber`
 * under an unchanged handle, so the site deletes its copy. The site's
 * `uamsweb_brand_organization` fieldset, the only site reference to it, reads it
 * from the add-on.
 *
 * @command php artisan test --compact tests/Feature/Blueprints/GlobalLocationNumberFieldMoveTest.php
 */

// Fieldset::find() Blink-caches resolved definitions; flush so a cached copy
// cannot answer for the files on disk.
beforeEach(fn () => Blink::flush());

/**
 * Every `field:` string reference anywhere in a parsed YAML tree.
 *
 * @param  array<mixed>  $node
 * @return list<string>
 */
function globalLocationNumberFieldReferences(array $node): array
{
    $found = [];

    foreach ($node as $key => $value) {
        if ($key === 'field' && \is_string($value)) {
            $found[] = $value;
        } elseif (\is_array($value)) {
            array_push($found, ...globalLocationNumberFieldReferences($value));
        }
    }

    return $found;
}

/**
 * The `globallocationnumber` field a resolved fieldset carries.
 *
 * @param  Statamic\Fields\Fieldset  $fieldset  The resolved fieldset.
 * @return Field The field.
 */
function globalLocationNumberField(Statamic\Fields\Fieldset $fieldset): Field
{
    $field = $fieldset->fields()->get('globallocationnumber');

    if (! $field instanceof Field) {
        throw new RuntimeException("`{$fieldset->handle()}` carries no `globallocationnumber` field.");
    }

    return $field;
}

it('no longer defines the field in the site identifiers fieldset', function (): void {
    $parsed = Yaml::parseFile(resource_path('fieldsets/uamsweb_common_identifiers.yaml'));
    $fields = \is_array($parsed) && \is_array($parsed['fields'] ?? null) ? $parsed['fields'] : [];
    $handles = collect($fields)->pluck('handle')->all();

    // The neighbors stay, so an empty or unreadable file cannot pass
    expect($handles)->toContain('pubmed_author_id', 'gtm_id')
        ->and($handles)->not->toContain('globallocationnumber');
})->coversNothing();

it('serves the field from the add-on namespace', function (): void {
    $resolved = Fieldset::find('aether-campus::uamsweb_common_identifiers');

    expect($resolved)->not->toBeNull();

    /** @var Statamic\Fields\Fieldset $resolved */
    $field = globalLocationNumberField($resolved);

    expect($field->type())->toBe('identifier')
        ->and($field->get('preset'))->toBe('global_location_number');
})->coversNothing();

it('reads the field in the brand organization fieldset from the add-on', function (): void {
    $brand = Yaml::parseFile(resource_path('fieldsets/uamsweb_brand_organization.yaml'));

    if (! \is_array($brand)) {
        throw new RuntimeException('`uamsweb_brand_organization.yaml` did not parse to a mapping.');
    }

    $references = globalLocationNumberFieldReferences($brand);

    expect($references)->toContain('aether-campus::uamsweb_common_identifiers.globallocationnumber')
        ->and($references)->not->toContain('uamsweb_common_identifiers.globallocationnumber');

    // The brand fieldset resolves the field through the add-on
    /** @var Statamic\Fields\Fieldset $resolved */
    $resolved = Fieldset::find('uamsweb_brand_organization');

    expect(globalLocationNumberField($resolved)->type())->toBe('identifier');
})->coversNothing();

it('references the field by the site namespace nowhere under resources', function (): void {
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

        foreach (globalLocationNumberFieldReferences($parsed) as $reference) {
            if ($reference === 'uamsweb_common_identifiers.globallocationnumber') {
                $bare[] = $file->getFilename().': '.$reference;
            }
        }
    }

    expect($scanned)->toBeGreaterThan(0)
        ->and($bare)->toBe([]);
})->coversNothing();
