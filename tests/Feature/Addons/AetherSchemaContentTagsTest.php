<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The schema tags and the modifier `uams-web/aether-schema` serves (#2800) stay usable in content.
 *
 * The schema templates in `content/` call them by handle. `@default` covers only tags and modifiers
 * registered from `App\`, so the add-on has to allow its own names; version 0.5.0 did not, and every
 * one of them rendered nothing (UAMS-Web/aether-schema#152).
 *
 * @command  php artisan test --compact tests/Feature/Addons/AetherSchemaContentTagsTest.php
 */
it('serves the tag from the add-on', function (string $handle): void {
    expect(app('statamic.tags')[$handle] ?? null)->toStartWith('UAMSWeb\\Aether\\Schema\\Tags\\');
})->with('aether schema content tags')->coversNothing();

it('serves `digital_source_type_value_schema` from the add-on', function (): void {
    expect(app('statamic.modifiers')['digital_source_type_value_schema'] ?? null)
        ->toStartWith('UAMSWeb\\Aether\\Schema\\Modifiers\\');
})->coversNothing();

it('lets content parsing run it', function (string $template): void {
    $violations = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$violations): void {
        if (str_contains($logged->message, 'Runtime Access Violation')) {
            $violations[] = $logged->message;
        }
    });

    // Untrusted, as a field with Antlers enabled is parsed
    Antlers::parse($template, ['source' => 'made']);

    expect($violations)->toBe([]);
})->with(function (): Generator {
    foreach (aetherSchemaContentTags() as $handle) {
        yield $handle => ['{{ '.$handle.' }}'];
    }

    yield 'digital_source_type_value_schema' => ['{{ source | digital_source_type_value_schema }}'];
})->coversNothing();

dataset('aether schema content tags', aetherSchemaContentTags());

/**
 * The handles whose site copies were removed in favor of the add-on's.
 *
 * @return list<string>
 */
function aetherSchemaContentTags(): array
{
    return [
        'schema_administrative_areas',
        'schema_amenity_features',
        'schema_geo_coordinates',
        'schema_language',
        'schema_languages',
        'schema_location_contact_points',
        'schema_location_identifiers',
        'schema_medical_codes',
        'schema_object',
        'schema_org_term_uris',
        'schema_payment_methods',
        'schema_place',
        'schema_pronounceable_text',
        'schema_pronouns',
    ];
}
