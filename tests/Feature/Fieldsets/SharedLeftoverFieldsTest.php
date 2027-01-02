<?php

declare(strict_types=1);

use Statamic\Facades\Fieldset;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The 16 shared fields `uams-web/aether-shared` serves since v0.8.0 (UAMS-Web/uams-statamic#1875).
 *
 * The site and the add-ons once reached them through bare references, which resolve to
 * the site's own `resources/fieldsets`. Each add-on now names `aether-shared::`, the site's
 * own references do too, and the site's copies are gone. These cases fail when a copy
 * returns, when a bare reference to one of the fields returns in the site or in an installed
 * add-on, or when a namespaced reference stops resolving. The last case widens that to every
 * add-on field the site's blueprints and fieldsets name, since an add-on release can delete one.
 *
 * @command  php artisan test --compact tests/Feature/Fieldsets/SharedLeftoverFieldsTest.php
 */

/**
 * The served fields, by fieldset.
 *
 * @return array<string, list<string>>
 */
function sharedLeftoverFields(): array
{
    return [
        'uamsweb_common_status' => ['editors_only', 'date', 'password_protected', 'visibility_password', 'is_password_hashed'],
        'uamsweb_common_google' => ['google_business_profile_query', 'google_business_profile_cid', 'google_business_profile_exclude_query', 'google_business_profile_category'],
        'uamsweb_common_fad_hours_rule' => ['service_mode', 'status', 'time_span'],
        'uamsweb_common_identifiers' => ['npi', 'google_business_profile_cid', 'google_business_profile_cid_multiple'],
    ];
}

/**
 * Every `field:` reference to one of the served fields in the YAML under the given roots,
 * as `path:line => reference`, with or without a namespace.
 *
 * @param  list<string>  $roots  Directories relative to the site root.
 * @return array<string, string>
 */
function sharedLeftoverReferences(array $roots): array
{
    $alternatives = [];
    foreach (sharedLeftoverFields() as $fieldset => $handles) {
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
    foreach (sharedLeftoverFields() as $fieldset => $handles) {
        foreach ($handles as $handle) {
            yield $fieldset.'.'.$handle => [$fieldset, $handle];
        }
    }
});

it('deletes the site fieldsets the move left empty', function (string $fieldset): void {
    expect(resource_path('fieldsets/'.$fieldset.'.yaml'))->not->toBeFile();
})->coversNothing()->with(['uamsweb_common_status', 'uamsweb_common_google']);

it('leaves no bare reference to a served field in the site or an installed add-on', function (): void {
    $references = sharedLeftoverReferences(['resources', 'vendor/uams-web']);
    $bare = array_filter($references, fn (string $reference): bool => ! str_contains($reference, '::'));

    // The scan must see the references it is meant to judge: the site's own global and
    // organization fieldset name four of the served fields, so an empty scan is a blind one.
    expect(count($references))->toBeGreaterThan(4)
        ->and($bare)->toBe([]);
})->coversNothing();

it('resolves every namespaced reference to the add-on copy', function (): void {
    $references = sharedLeftoverReferences(['resources', 'vendor/uams-web']);
    expect($references)->not->toBe([]);

    foreach (array_unique($references) as $reference) {
        expect($reference)->toStartWith('aether-shared::');

        [$fieldset, $handle] = explode('.', $reference, 2);
        expect(Fieldset::find($fieldset)?->field($handle))->not->toBeNull();
    }
})->coversNothing();

it('resolves every add-on field reference the site makes', function (): void {
    // An add-on release that deletes a field breaks a site reference to it silently: the field
    // drops out of the blueprint. `aether-clinical` v0.6.0 removed `uamsweb_common_fad.clinical_locations`,
    // which the hospital affiliation term blueprint still named through `aether-clinical::`.
    $references = [];
    $finder = Finder::create()->files()->name('*.yaml')->in(array_filter(
        // The fields of the site's forms are in the private forms submodule (#2890)
        [resource_path('blueprints'), resource_path('fieldsets'), resource_path('forms/blueprints')],
        is_dir(...),
    ));
    foreach ($finder as $file) {
        foreach (explode("\n", $file->getContents()) as $index => $line) {
            if (preg_match('~^\s*field:\s*[\'"]?([\w-]+::\w+)\.(\w+)[\'"]?\s*$~', $line, $match) === 1) {
                $references[$file->getRelativePathname().':'.($index + 1)] = [$match[1], $match[2]];
            }
        }
    }

    $unresolved = array_keys(array_filter(
        $references,
        fn (array $reference): bool => Fieldset::find($reference[0])?->field($reference[1]) === null,
    ));

    // A scan that finds nothing judges nothing: the site names well over a hundred add-on fields.
    expect(count($references))->toBeGreaterThan(100)
        ->and($unresolved)->toBe([]);
})->coversNothing();
