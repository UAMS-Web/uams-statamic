<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\Support\ServedResources;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The directory lists the site-wide guard tests scan (UAMS-Web/uams-statamic#1810).
 *
 * `ServedResources` reads the blueprint, fieldset and view directories the site's add-ons
 * register when they boot. These pin that the lists reach every file an installed add-on ships in
 * those kinds of directory, so a guard built on them cannot quietly skip an add-on, and that they
 * leave third-party packages out.
 *
 * @command  php artisan test --compact tests/Feature/Addons/ServedResourcesTest.php
 */

/**
 * Every directory the three lists hold.
 *
 * @return list<string>
 */
function servedResourceDirectories(): array
{
    return [
        ...array_values(ServedResources::blueprintDirectories()),
        ...array_values(ServedResources::fieldsetDirectories()),
        ...array_values(ServedResources::viewDirectories()),
    ];
}

it('starts each list with the site\'s own directory', function (): void {
    expect(array_key_first(ServedResources::blueprintDirectories()))->toBe('resources/blueprints')
        ->and(ServedResources::label(ServedResources::fieldsetDirectories()['']))->toBe('resources/fieldsets')
        ->and(array_key_first(ServedResources::viewDirectories()))->toBe('resources/views');
});

it('reaches every blueprint, fieldset and view file an installed add-on ships', function (): void {
    $directories = servedResourceDirectories();
    $shipped = 0;
    $unreached = [];

    // The kinds of resource directory an add-on serves blueprints, fieldsets and views from
    $kinds = ['blueprints', 'collection-blueprints', 'fieldsets', 'views', 'field-views', 'search-views'];

    foreach (glob(base_path('vendor/uams-web/aether-*/resources/*'), GLOB_ONLYDIR) ?: [] as $resource) {
        if (! in_array(basename($resource), $kinds, true)) {
            continue;
        }

        foreach (File::allFiles($resource) as $file) {
            $shipped++;
            $path = str_replace('\\', '/', $file->getPathname());
            $reached = array_filter($directories, fn (string $directory): bool => str_starts_with($path, $directory.'/'));

            if ($reached === []) {
                $unreached[] = ServedResources::label($path);
            }
        }
    }

    // Floor: the add-ons ship hundreds of these files, so an empty glob cannot pass.
    expect($shipped)->toBeGreaterThan(100)
        ->and($unreached)->toBe([]);
});

it('lists each kind of add-on directory', function (): void {
    // One known registration of each kind, so a list that came back empty fails by name.
    expect(ServedResources::blueprintDirectories())->toHaveKey('vendor/uams-web/aether-pages/resources/collection-blueprints/pages')
        ->and(ServedResources::fieldsetDirectories())->toHaveKey('aether-shared')
        ->and(ServedResources::label(ServedResources::fieldsetDirectories()['aether-shared']))->toBe('vendor/uams-web/aether-shared/resources/fieldsets')
        ->and(ServedResources::viewDirectories())->toHaveKey('vendor/uams-web/aether-pages/resources/views')
        ->and(ServedResources::viewDirectories())->toHaveKey('vendor/uams-web/aether-people/resources/search-views');
});

it('leaves third-party packages and nested site directories out', function (): void {
    $labels = array_map(ServedResources::label(...), servedResourceDirectories());
    $outside = array_filter($labels, fn (string $label): bool => ! str_starts_with($label, 'resources/') && ! str_starts_with($label, 'vendor/uams-web/aether-'));

    // Peak tools registers a fieldset namespace and Statamic its own views; neither is listed.
    expect(array_values($outside))->toBe([])
        ->and(ServedResources::fieldsetDirectories())->not->toHaveKey('statamic-peak-tools')
        // The site's `resources/views/vendor/...` overrides are read through `resources/views`.
        ->and(array_filter($labels, fn (string $label): bool => str_starts_with($label, 'resources/views/')))->toBe([]);
});

it('tells an add-on path from a site or third-party path', function (): void {
    expect(ServedResources::isAddon(base_path('vendor/uams-web/aether-pages/resources/views')))->toBeTrue()
        ->and(ServedResources::isAddon(resource_path('views')))->toBeFalse()
        ->and(ServedResources::isAddon(base_path('vendor/statamic/cms/resources/views')))->toBeFalse()
        ->and(ServedResources::isAddon(base_path('vendor/uams-web/patches-statamic-cms')))->toBeFalse();
});
