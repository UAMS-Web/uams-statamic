<?php

declare(strict_types=1);

use Statamic\Facades\Blink;
use Statamic\Facades\Fieldset;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/**
 * #1877: `aether-people` v0.13.0 serves the 10 identifier fields that only
 * people blueprints use, under unchanged handles, so the site deletes its
 * copies. `pubmed_author_id` stays in the site until #1881 moves it to
 * `aether-shared` with the replicator that references it.
 *
 * @command php artisan test --compact tests/Feature/Blueprints/PeopleIdentifierFieldsMoveTest.php
 */

// Fieldset::find() Blink-caches resolved definitions; flush so a cached copy
// cannot answer for the files on disk.
beforeEach(fn () => Blink::flush());

/**
 * The identifier fields the add-on serves.
 *
 * @return list<string>
 */
function peopleIdentifierMovedFields(): array
{
    return [
        'orcid_id',
        'researcherid',
        'scopus_author_id',
        'google_scholar_author_id',
        'pmid',
        'epic_ser_id',
        'workday_universal_id',
        'workday_employee_id',
        'workday_contingent_worker_id',
        'workday_student_id',
    ];
}

/**
 * Every `field:` string reference anywhere in a parsed YAML tree.
 *
 * @param  array<mixed>  $node
 * @return list<string>
 */
function peopleIdentifierFieldReferences(array $node): array
{
    $found = [];

    foreach ($node as $key => $value) {
        if ($key === 'field' && \is_string($value)) {
            $found[] = $value;
        } elseif (\is_array($value)) {
            array_push($found, ...peopleIdentifierFieldReferences($value));
        }
    }

    return $found;
}

it('no longer defines the moved fields in the site identifiers fieldset', function (string $handle): void {
    $parsed = Yaml::parseFile(resource_path('fieldsets/uamsweb_common_identifiers.yaml'));
    $fields = \is_array($parsed) && \is_array($parsed['fields'] ?? null) ? $parsed['fields'] : [];

    // The read must see the fields the site keeps, or an empty list passes every row
    expect(collect($fields)->pluck('handle')->all())->toContain('pubmed_author_id')
        ->not->toContain($handle);
})->with(peopleIdentifierMovedFields())->coversNothing();

it('serves each moved field from the add-on namespace', function (string $handle): void {
    $resolved = Fieldset::find('aether-people::uamsweb_common_identifiers');

    expect($resolved)->not->toBeNull();

    /** @var Statamic\Fields\Fieldset $resolved */
    expect($resolved->fields()->all()->keys()->all())->toContain($handle);
})->with(peopleIdentifierMovedFields())->coversNothing();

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

        foreach (peopleIdentifierFieldReferences($parsed) as $reference) {
            foreach (peopleIdentifierMovedFields() as $handle) {
                if ($reference === "uamsweb_common_identifiers.{$handle}") {
                    $bare[] = $file->getFilename().': '.$reference;
                }
            }
        }
    }

    expect($scanned)->toBeGreaterThan(0)
        ->and($bare)->toBe([]);
})->coversNothing();
