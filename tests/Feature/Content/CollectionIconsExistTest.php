<?php

declare(strict_types=1);

use Statamic\Entries\Collection as EntryCollection;
use Statamic\Facades\Collection;
use Tests\TestCase;

/**
 * Every collection's `icon` names an icon the installed `statamic/cms` ships (UAMS-Web/uams-statamic#1885).
 *
 * The Control Panel renders a collection's icon by name from `resources/svg/icons/`, and a
 * name with no file there renders nothing: no error, just a row without an icon. The
 * `classifieds` collection set `icon: tags`, which Statamic 6 does not have, and showed no
 * icon in the Collections list for that reason.
 *
 * Reads every collection Statamic loads, content and add-on alike, so the next icon name
 * that does not exist, or one a Statamic upgrade removes, fails here instead of going
 * unnoticed in the Control Panel. A collection with no `icon` reports Statamic's default,
 * `collections`, which the set ships, so it passes.
 *
 * @command  php artisan test --compact tests/Feature/Content/CollectionIconsExistTest.php
 */
uses(TestCase::class);

it('gives every collection an icon that exists in the installed Statamic icon set', function (): void {
    $iconDirectory = base_path('vendor/statamic/cms/resources/svg/icons');
    expect(is_dir($iconDirectory))->toBeTrue("Statamic's icon directory is missing: {$iconDirectory}");

    // Read every collection's icon name
    $icons = [];
    foreach (Collection::all() as $item) {
        $collection = mustBe(EntryCollection::class, $item, 'a loaded collection');
        $handle = mustBeString($collection->handle(), 'a collection handle');
        $icons[$handle] = mustBeString($collection->icon(), "the icon of the {$handle} collection");
    }

    // Guard against an empty read passing as a clean one
    expect($icons)->not->toBeEmpty('no collection was loaded');

    // Keep only the icons with no SVG file
    $missing = [];
    foreach ($icons as $handle => $icon) {
        if (! is_file("{$iconDirectory}/{$icon}.svg")) {
            $missing[] = "{$handle}: {$icon}";
        }
    }

    expect($missing)->toBe([]);
})->coversNothing();
