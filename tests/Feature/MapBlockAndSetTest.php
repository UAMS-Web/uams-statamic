<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

uses(TestCase::class);

/**
 * Coverage for the map Page Builder block (UAMS-Web/uams-statamic-archive#987) and Bard set (UAMS-Web/uams-statamic-archive#988): both are
 * thin editor entry points that feed a `gps` coordinate to the shared map viewer
 * partial (UAMS-Web/uams-statamic-archive#986) — no duplicated map markup.
 *
 * @command  php artisan test --compact tests/Feature/MapBlockAndSetTest.php
 */

/**
 * Render a set/block partial with a coordinate + the real viewer config.
 *
 * @param  array<string, mixed>|null  $coordinate
 */
function renderMapSet(string $partial, ?array $coordinate): string
{
    return (string) Antlers::parse("{{ partial:{$partial} }}", [
        'map' => $coordinate,
        'caption' => 'Main Campus',
        'height' => 400,
        'config' => ['maps' => ['viewer' => config('maps.viewer')]],
    ]);
}

it('renders the map Bard set through the shared viewer', function (): void {
    $html = renderMapSet('sets/map', ['lat' => 34.7492719, 'lng' => -92.3198281, 'zoom' => 16]);

    expect($html)
        ->toContain('data-map-viewer')
        ->toContain('data-lat="34.7492719"')
        ->toContain('data-lng="-92.3198281"')
        // Caption becomes the map's accessible name, and height is passed through.
        ->toContain('aria-label="Map of Main Campus"')
        ->toContain('height: 400px;');
});

it('renders nothing for an empty map Bard set', function (): void {
    expect(trim(renderMapSet('sets/map', null)))->toBe('');
});

it('renders the map Page Builder block through the shared viewer', function (): void {
    $html = renderMapSet('page_builder/uamsweb_block_map', ['lat' => 34.7492719, 'lng' => -92.3198281, 'zoom' => 16]);

    expect($html)
        ->toContain('data-map-viewer')
        ->toContain('data-lat="34.7492719"');
});

it('renders nothing for an empty map Page Builder block', function (): void {
    expect(trim(renderMapSet('page_builder/uamsweb_block_map', null)))->toBe('');
});

it('registers the map block and Bard set against the shared fieldset', function (): void {
    // A gps coordinate plus presentation options, served by aether-map-embeds (#2337).
    /** @var array<string, mixed> $fieldset */
    $fieldset = Yaml::parseFile(base_path('vendor/uams-web/aether-map-embeds/resources/fieldsets/uamsweb_common_map.yaml'));
    /** @var list<array<string, mixed>> $fields */
    $fields = $fieldset['fields'] ?? [];
    $handles = collect($fields)->pluck('handle')->all();
    expect($handles)->toContain('map', 'caption', 'height', 'zoom');

    $mapField = collect($fields)->firstWhere('handle', 'map');
    /** @var array{field: array{type: string}} $mapField */
    expect($mapField['field']['type'])->toBe('gps');

    // aether-map-embeds registers the Page Builder block and the Bard set on the
    // aether-page-builder registry, so read the sets it builds for each kind.
    $registry = mustBe(BlockRegistry::class, app(BlockRegistry::class), 'the page-builder block registry');
    $registered = static function (string $kind, string $handle) use ($registry): mixed {
        $found = null;
        foreach ($registry->grouped($kind) as $group) {
            // Take the entry from whichever group lists it
            $sets = is_array($group['sets'] ?? null) ? $group['sets'] : [];
            $found ??= $sets[$handle] ?? null;
        }

        return is_array($found) ? $found['fields'] ?? null : null;
    };

    expect($registered(BlockRegistry::BLOCK, 'uamsweb_block_map'))->toBe([['import' => 'aether-map-embeds::uamsweb_common_map']])
        ->and($registered(BlockRegistry::SET, 'map'))->toBe([['import' => 'aether-map-embeds::uamsweb_common_map']]);
});
