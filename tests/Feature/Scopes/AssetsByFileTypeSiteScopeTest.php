<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Assets\QueryBuilder;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Scope;
use Tests\Support\AssetReferenceSweep;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Fieldtypes\Scopes\AssetsByFileType;

/**
 * The `assets_by_file_type` scope is the one `aether-fieldtypes` ships (#2568).
 *
 * The add-on tests what the scope keeps and drops. It cannot test this site's
 * asset container, which is backed by the database, so one query here does.
 *
 * @command  php artisan test --compact tests/Feature/Scopes/AssetsByFileTypeSiteScopeTest.php
 */
uses(StacheIsolatedTestCase::class);

const FILE_TYPE_CONTAINER = 'file_type_probe';
const FILE_TYPE_DISK = 'file_type_probe_disk';

/**
 * The basenames of the probe container's assets the registered scope keeps.
 *
 * @param  list<string>  $queryScopes
 * @return array<int, string>
 */
function fileTypeScopeBasenames(array $queryScopes): array
{
    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::find(FILE_TYPE_CONTAINER);
    /** @var QueryBuilder $query */
    $query = $container->queryAssets();

    /** @var AssetsByFileType $scope */
    $scope = Scope::find('assets_by_file_type');
    $scope->apply($query, ['queryScopes' => $queryScopes]);

    /** @var Collection<int, Asset> $assets */
    $assets = $query->get();

    return $assets
        ->map(fn (Asset $asset): string => $asset->basename())
        ->sort()
        ->values()
        ->all();
}

beforeEach(function (): void {
    Storage::fake(FILE_TYPE_DISK);
    /** @var StatamicAssetContainer $newContainer */
    $newContainer = AssetContainer::make(FILE_TYPE_CONTAINER);
    $newContainer->disk(FILE_TYPE_DISK);
    $newContainer->title('File Type Probe');
    $newContainer->save();

    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::find(FILE_TYPE_CONTAINER);

    // The scope reads the stored MIME type, so each file needs real content
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($image);
    Storage::disk(FILE_TYPE_DISK)->put('photo.png', (string) ob_get_clean());
    Storage::disk(FILE_TYPE_DISK)->put('report.pdf', "%PDF-1.4\n%%EOF\n");

    foreach (['photo.png', 'report.pdf'] as $basename) {
        $container->makeAsset($basename)->save();
    }
});

afterEach(function (): void {
    $container = AssetContainer::find(FILE_TYPE_CONTAINER);

    if ($container instanceof StatamicAssetContainer) {
        // Delete without Statamic's asset reference sweep, which walks every entry,
        // term and global per delete (UAMS-Web/uams-statamic-archive#2500)
        AssetReferenceSweep::withoutSweep(function () use ($container): void {
            foreach (['photo.png', 'report.pdf'] as $basename) {
                $container->asset($basename)?->delete();
            }

            $container->delete();
        });
    }
});

it("resolves the handle to the add-on's class and registers no alias", function (): void {
    $handles = app('statamic.scopes')->keys();

    expect(Scope::find('assets_by_file_type'))->toBeInstanceOf(AssetsByFileType::class)
        // Control: the registry lists the handle, so an alias would be listed too
        ->and($handles->all())->toContain('assets_by_file_type')
        ->and($handles->filter(fn (string $handle): bool => str_starts_with($handle, 'assets_by_file_type_'))->all())->toBe([]);
})->coversNothing();

it('narrows a database-backed container by stored MIME type', function (array $queryScopes, array $expected): void {
    /** @var list<string> $queryScopes */
    expect(fileTypeScopeBasenames($queryScopes))->toBe($expected);
})->with([
    'images' => [['assets_by_file_type_image'], ['photo.png']],
    'PDF' => [['assets_by_file_type_application_pdf'], ['report.pdf']],
    'no restriction' => [['assets_by_file_type'], ['photo.png', 'report.pdf']],
])->coversNothing();
