<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

uses(TestCase::class);

/**
 * What the host relies on `uams-web/aether-map-embeds` for: the Map block and Bard set in the
 * page builder, and the `partials/map` viewer with its script. The add-on's own tests cover
 * the views.
 *
 * @command  php artisan test --compact tests/Feature/MapBlockAndSetTest.php
 */
it('offers the Map block and Bard set in the page builder', function (): void {
    $registry = mustBe(BlockRegistry::class, app(BlockRegistry::class), 'the page-builder block registry');

    // Collect the handles of one kind across every picker group
    $handles = static function (string $kind) use ($registry): array {
        $found = [];
        foreach ($registry->grouped($kind) as $group) {
            $found += is_array($group['sets'] ?? null) ? $group['sets'] : [];
        }

        return array_keys($found);
    };

    expect($handles(BlockRegistry::BLOCK))->toContain('uamsweb_block_map')
        ->and($handles(BlockRegistry::SET))->toContain('map');
});

it('renders a stored coordinate with the add-on viewer and script', function (): void {
    $html = (string) Antlers::parse('{{ partial:map :coordinate="map" }}', [
        'map' => ['lat' => 34.7492719, 'lng' => -92.3198281, 'zoom' => 16],
        'config' => ['maps' => ['viewer' => config('maps.viewer')]],
    ]);

    expect($html)
        ->toContain('data-map-viewer')
        ->toContain('vendor/aether-map-embeds/viewer/map-viewer.js')
        ->and(config('statamic.system.view_config_allowlist'))->toContain('maps.viewer');
});
