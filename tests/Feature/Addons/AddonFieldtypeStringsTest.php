<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The Schema Type, Partial Date, GPS and Quantitative Value fieldtypes read their labels from their own
 * add-ons (#2124): `aether-schema` loads its `lang/` and `aether-fieldtypes` its `resources/lang/`, each
 * under the add-on's slug as the namespace. The site once kept a second copy of every one of
 * these strings under `statamic::`, which no add-on read and one of which had drifted.
 *
 * @command php artisan test --compact tests/Feature/Addons/AddonFieldtypeStringsTest.php
 */

/**
 * Every string an add-on ships in its `fieldtypes.php`, keyed by its dotted key.
 *
 * @return array<string, string>
 */
function addonFieldtypeStrings(string $file): array
{
    /** @var array<string, mixed> $strings */
    $strings = require base_path($file);

    /** @var array<string, string> */
    return Arr::dot($strings);
}

dataset('addon fieldtype strings', [
    'aether-schema' => ['aether-schema', 'vendor/uams-web/aether-schema/lang/en/fieldtypes.php', 23],
    'aether-fieldtypes' => ['aether-fieldtypes', 'vendor/uams-web/aether-fieldtypes/resources/lang/en/fieldtypes.php', 143],
]);

it('resolves every fieldtype string to the wording the add-on ships', function (string $namespace, string $file, int $count): void {
    $strings = addonFieldtypeStrings($file);

    // The add-on's file is read, so a wrong path cannot pass as an empty set
    expect($strings)->toHaveCount($count);

    foreach ($strings as $key => $wording) {
        expect(__("{$namespace}::fieldtypes.{$key}"))->toBe($wording);
    }
})->with('addon fieldtype strings')->coversNothing();

it('keeps no site copy of an add-on fieldtype string under the statamic namespace', function (string $namespace, string $file, int $count): void {
    $strings = addonFieldtypeStrings($file);
    expect($strings)->toHaveCount($count);

    // Statamic ships none of these keys, so a hit is a copy in lang/vendor/statamic
    $copies = array_values(array_filter(
        array_keys($strings),
        fn (string $key): bool => Lang::has("statamic::fieldtypes.{$key}"),
    ));

    expect($copies)->toBe([]);
})->with('addon fieldtype strings')->coversNothing();

it('shows the Schema Type stop-here prompt in the add-on wording', function (): void {
    expect(__('aether-schema::fieldtypes.schema_type.field.stop_here_use_type', ['type' => 'Hospital']))
        ->toBe('Stop here and use Hospital');
})->coversNothing();
