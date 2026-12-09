<?php

declare(strict_types=1);

use Statamic\Facades\Fieldset;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The 14 `uamsweb_common_*` fields `uams-web/aether-shared` serves since v0.9.0 (#1881).
 *
 * #1879 decided they move to the add-on with their handles unchanged. The site's
 * `uamsweb_brand_organization` fieldset reached 8 of them through bare references, which
 * resolve to the site's own `resources/fieldsets`; it now names `aether-shared::`, and the
 * site's copies are gone. These cases fail when a copy returns, when a bare reference to one
 * of the fields returns in the site or in an installed add-on, or when a namespaced reference
 * stops resolving. `pubmed_author_id` keeps its site copy until the `aether-people` release
 * that reads it through `aether-shared::` is required.
 *
 * @command  php artisan test --compact tests/Feature/Fieldsets/UnreferencedCommonFieldsMoveTest.php
 */

/**
 * The served fields, by fieldset.
 *
 * @return array<string, list<string>>
 */
function unreferencedCommonFields(): array
{
    return [
        'uamsweb_common_fad_medline' => ['medline_code_type', 'medline_code_id', 'medline_data_verification'],
        'uamsweb_common_identifiers' => ['pubmed_author_id_replicator', 'va_station_id', 'va_station_substation_id', 'duns', 'isicv4', 'iso6523code', 'leicode', 'naics', 'taxid', 'tickersymbol', 'vatid'],
    ];
}

/**
 * Every `field:` reference to one of the served fields in the YAML under the given roots,
 * as `path:line => reference`, with or without a namespace.
 *
 * @param  list<string>  $roots  Directories relative to the site root.
 * @return array<string, string>
 */
function unreferencedCommonFieldReferences(array $roots): array
{
    $alternatives = [];
    foreach (unreferencedCommonFields() as $fieldset => $handles) {
        $alternatives[] = preg_quote($fieldset, '~').'\.(?:'.implode('|', array_map(fn (string $h): string => preg_quote($h, '~'), $handles)).')';
    }
    $pattern = '~^\s*field:\s*[\'"]?((?:[\w-]+::)?(?:'.implode('|', $alternatives).'))[\'"]?\s*$~';

    $found = [];
    $finder = Finder::create()->files()->name('*.yaml')->in(array_map(base_path(...), $roots));
    foreach ($finder as $file) {
        foreach (explode("\n", $file->getContents()) as $index => $line) {
            if (preg_match($pattern, $line, $match) === 1) {
                $found[$file->getRelativePathname().':'.($index + 1)] = $match[1];
            }
        }
    }

    return $found;
}

it('keeps no site copy of a served field', function (string $fieldset, string $handle): void {
    $path = resource_path('fieldsets/'.$fieldset.'.yaml');
    $parsed = is_file($path) ? Yaml::parseFile($path) : [];
    $fields = is_array($parsed) && is_array($parsed['fields'] ?? null) ? $parsed['fields'] : [];
    $handles = collect($fields)->pluck('handle')->all();

    expect($handles)->not->toContain($handle);
})->coversNothing()->with(function (): Generator {
    foreach (unreferencedCommonFields() as $fieldset => $handles) {
        foreach ($handles as $handle) {
            yield $fieldset.'.'.$handle => [$fieldset, $handle];
        }
    }
});

it('keeps the identifier fields the site still owns', function (): void {
    $parsed = Yaml::parseFile(resource_path('fieldsets/uamsweb_common_identifiers.yaml'));
    $fields = is_array($parsed) && is_array($parsed['fields'] ?? null) ? $parsed['fields'] : [];

    expect(collect($fields)->pluck('handle')->all())->toBe(['pubmed_author_id', 'gtm_id']);
})->coversNothing();

it('deletes the medline fieldset the move left empty', function (): void {
    expect(resource_path('fieldsets/uamsweb_common_fad_medline.yaml'))->not->toBeFile();
})->coversNothing();

it('serves each field from the add-on namespace', function (string $fieldset, string $handle): void {
    expect(Fieldset::find('aether-shared::'.$fieldset)?->field($handle))->not->toBeNull();
})->coversNothing()->with(function (): Generator {
    foreach (unreferencedCommonFields() as $fieldset => $handles) {
        foreach ($handles as $handle) {
            yield $fieldset.'.'.$handle => [$fieldset, $handle];
        }
    }
});

it('leaves no bare reference to a served field in the site or an installed add-on', function (): void {
    $references = unreferencedCommonFieldReferences(['resources', 'vendor/uams-web']);
    $bare = array_filter($references, fn (string $reference): bool => ! str_contains($reference, '::'));

    // The scan must see the references it is meant to judge: the site's organization
    // fieldset names eight of the served fields, so an empty scan is a blind one.
    expect(count($references))->toBeGreaterThanOrEqual(8)
        ->and($bare)->toBe([]);
})->coversNothing();

it('resolves every namespaced reference to the add-on copy', function (): void {
    $references = unreferencedCommonFieldReferences(['resources', 'vendor/uams-web']);
    expect($references)->not->toBe([]);

    foreach (array_unique($references) as $reference) {
        expect($reference)->toStartWith('aether-shared::');

        [$fieldset, $handle] = explode('.', $reference, 2);
        expect(Fieldset::find($fieldset)?->field($handle))->not->toBeNull();
    }
})->coversNothing();
