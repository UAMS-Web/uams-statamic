<?php

declare(strict_types=1);

use App\Models\Asset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\AssetContainer;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Behavior of the asset metadata model outside the database: the container-disk timestamp, the
 * timestamp parsing, the save and delete hooks, the YAML file it writes and deletes, its
 * connection and table, and the JSON it decodes on assignment (#867).
 *
 * The hooks are fired directly and the YAML methods invoked by reflection, so no row is saved and
 * every file goes to a directory of the test's own.
 *
 * @command  php artisan test --compact tests/Feature/Models/AssetModelBehaviorTest.php
 */
uses(TestCase::class);

beforeEach(function (): void {
    $this->assetModelRoot = storage_path('framework/testing/asset-model-'.uniqid('', true));
    File::ensureDirectoryExists($this->assetModelRoot.'/disk');
    File::ensureDirectoryExists($this->assetModelRoot.'/yaml');

    config(['filesystems.disks.asset_model_probe' => ['driver' => 'local', 'root' => $this->assetModelRoot.'/disk']]);
    Config::set('asset_metadata.yaml_directory', $this->assetModelRoot.'/yaml');
});

afterEach(function (): void {
    Asset::$skipYamlSync = true;
    File::deleteDirectory($this->assetModelRoot);
});

/**
 * Let `AssetContainer::find()` resolve the probe container, on the probe disk, and nothing else.
 */
function assetModelStubContainer(): void
{
    $container = mustBe(StatamicAssetContainer::class, AssetContainer::make('asset_model_probe'), 'the probe container');
    $container->disk('asset_model_probe');

    AssetContainer::shouldReceive('find')->andReturnUsing(
        fn (mixed $handle) => $handle === 'asset_model_probe' ? $container : null
    );
}

/**
 * Fire one of the model's events on it, as Eloquent does around a save or a delete.
 */
function assetModelFire(Asset $model, string $event): void
{
    (new ReflectionMethod($model, 'fireModelEvent'))->invoke($model, $event);
}

/**
 * Run one of the model's YAML methods.
 */
function assetModelYaml(Asset $model, string $method): void
{
    (new ReflectionMethod($model, $method))->invoke($model);
}

/**
 * Parse a timestamp attribute through the model's private parser, from a model whose attribute is
 * the given raw value.
 */
function assetModelCarbonFrom(mixed $value): ?Carbon
{
    $model = new class extends Asset
    {
        public mixed $probeValue = null;

        public function getAttribute($key): mixed
        {
            return $this->probeValue;
        }
    };
    $model->probeValue = $value;

    $parsed = (new ReflectionMethod(Asset::class, 'carbonFromModelAttribute'))->invoke(null, $model, 'updated_at');

    expect($parsed === null || $parsed instanceof Carbon)->toBeTrue();

    return $parsed instanceof Carbon ? $parsed : null;
}

/**
 * The `last_modified` the model's meta carries.
 */
function assetModelLastModified(Asset $model): mixed
{
    $meta = $model->getAttribute('meta');

    expect($meta)->toBeArray();

    return is_array($meta) ? ($meta['last_modified'] ?? null) : null;
}

// --- ensureMetaLastModified(): the container disk ------------------------------

it('reads last_modified from the container disk when the file exists there', function (): void {
    assetModelStubContainer();
    File::put($this->assetModelRoot.'/disk/photo.jpg', 'x');
    touch($this->assetModelRoot.'/disk/photo.jpg', 1_600_000_000);

    $meta = Asset::ensureMetaLastModified([], 'asset_model_probe', 'photo.jpg', Carbon::createFromTimestamp(1_700_000_000));

    expect($meta['last_modified'])->toBe(1_600_000_000);
});

it('reads the row rather than the disk root for an empty path', function (): void {
    assetModelStubContainer();
    touch($this->assetModelRoot.'/disk', 1_500_000_000);

    $meta = Asset::ensureMetaLastModified([], 'asset_model_probe', '', Carbon::createFromTimestamp(1_700_000_000));

    expect($meta['last_modified'])->toBe(1_700_000_000);
});

it('reads the row for a file the container disk does not have', function (): void {
    assetModelStubContainer();

    $meta = Asset::ensureMetaLastModified([], 'asset_model_probe', 'missing.jpg', Carbon::createFromTimestamp(1_700_000_000));

    expect($meta['last_modified'])->toBe(1_700_000_000);
});

it('reads the row for a container that does not exist', function (): void {
    assetModelStubContainer();

    $meta = Asset::ensureMetaLastModified([], 'no_such_container', 'photo.jpg', Carbon::createFromTimestamp(1_700_000_000));

    expect($meta['last_modified'])->toBe(1_700_000_000);
});

// --- carbonFromModelAttribute() --------------------------------------------------

it('returns a Carbon timestamp attribute as the same instance', function (): void {
    $timestamp = Carbon::createFromTimestamp(1_700_000_000);

    expect(assetModelCarbonFrom($timestamp))->toBe($timestamp);
});

it('parses no timestamp from a missing or empty attribute', function (mixed $value): void {
    expect(assetModelCarbonFrom($value))->toBeNull();
})->with([
    'null' => [null],
    'empty string' => [''],
    'array' => [['2024-01-02']],
]);

it('parses a DateTimeInterface timestamp attribute', function (): void {
    expect(assetModelCarbonFrom(new DateTimeImmutable('@1700000000'))?->getTimestamp())->toBe(1_700_000_000);
});

it('parses a scalar timestamp attribute', function (mixed $value, int $expected): void {
    expect(assetModelCarbonFrom($value)?->getTimestamp())->toBe($expected);
})->with([
    'date string' => ['2024-01-02 00:00:00 UTC', 1_704_153_600],
    'true' => [true, 1],
]);

// --- The saving hook -----------------------------------------------------------

it('sets last_modified from the row before a save', function (): void {
    $model = new Asset;
    $model->setAttribute('meta', ['data' => ['alt' => 'x']]);
    $model->setAttribute('updated_at', Carbon::createFromTimestamp(1_700_000_000));

    assetModelFire($model, 'saving');

    expect($model->getAttribute('meta'))->toBe(['data' => ['alt' => 'x'], 'last_modified' => 1_700_000_000]);
});

it('keeps the last_modified a row already carries', function (): void {
    $model = new Asset;
    $model->setAttribute('meta', ['last_modified' => 5]);
    $model->setAttribute('updated_at', Carbon::createFromTimestamp(1_700_000_000));

    assetModelFire($model, 'saving');

    expect(assetModelLastModified($model))->toBe(5);
});

it('reads the disk named by the row container and path before a save', function (): void {
    assetModelStubContainer();
    File::put($this->assetModelRoot.'/disk/photo.jpg', 'x');
    touch($this->assetModelRoot.'/disk/photo.jpg', 1_600_000_000);

    $model = new Asset;
    $model->setAttribute('container', 'asset_model_probe');
    $model->setAttribute('path', 'photo.jpg');
    $model->setAttribute('updated_at', Carbon::createFromTimestamp(1_700_000_000));

    assetModelFire($model, 'saving');

    expect(assetModelLastModified($model))->toBe(1_600_000_000);
});

it('reads a numeric container and path as strings before a save', function (): void {
    assetModelStubContainer();

    $model = new Asset;
    $model->setAttribute('container', 5);
    $model->setAttribute('path', 7);
    $model->setAttribute('updated_at', Carbon::createFromTimestamp(1_700_000_000));

    assetModelFire($model, 'saving');

    expect(assetModelLastModified($model))->toBe(1_700_000_000);
});

it('reads the row for a non-scalar container and path before a save', function (): void {
    assetModelStubContainer();

    $model = new Asset;
    $model->setAttribute('container', ['asset_model_probe']);
    $model->setAttribute('path', ['photo.jpg']);
    $model->setAttribute('updated_at', Carbon::createFromTimestamp(1_700_000_000));

    assetModelFire($model, 'saving');

    expect(assetModelLastModified($model))->toBe(1_700_000_000);
});

// --- The deleted hook and deleteMetadataYaml() --------------------------------------

it('deletes the YAML file of a deleted row when the dual-write is on', function (): void {
    Asset::$skipYamlSync = false;
    File::put($this->assetModelRoot.'/yaml/42.yml', 'id: 42');
    $model = new Asset;
    $model->setAttribute('id', 42);

    assetModelFire($model, 'deleted');

    expect(File::exists($this->assetModelRoot.'/yaml/42.yml'))->toBeFalse();
});

it('keeps the YAML file of a deleted row while the dual-write is off', function (): void {
    File::put($this->assetModelRoot.'/yaml/42.yml', 'id: 42');
    $model = new Asset;
    $model->setAttribute('id', 42);

    assetModelFire($model, 'deleted');

    expect(File::exists($this->assetModelRoot.'/yaml/42.yml'))->toBeTrue();
});

it('deletes no YAML file for a row without a key', function (): void {
    File::put($this->assetModelRoot.'/yaml/.yml', 'stray');

    assetModelYaml(new Asset, 'deleteMetadataYaml');

    expect(File::exists($this->assetModelRoot.'/yaml/.yml'))->toBeTrue();
});

it('deletes nothing and raises nothing when the YAML file is absent', function (): void {
    $model = new Asset;
    $model->setAttribute('id', 43);

    assetModelYaml($model, 'deleteMetadataYaml');

    expect(File::files($this->assetModelRoot.'/yaml'))->toBe([]);
});

// --- writeMetadataToYaml() ------------------------------------------------------

it('writes every column of the row to its YAML file', function (): void {
    $model = new Asset;
    $model->setAttribute('id', 7);
    $model->setAttribute('container', 'assets');
    $model->setAttribute('folder', 'photos');
    $model->setAttribute('basename', 'cat.jpg');
    $model->setAttribute('filename', 'cat');
    $model->setAttribute('extension', 'jpg');
    $model->setAttribute('path', 'photos/cat.jpg');
    $model->setAttribute('meta', ['data' => ['alt' => 'A cat']]);
    $model->setAttribute('created_at', Carbon::parse('2024-01-02 03:04:05', 'UTC'));
    $model->setAttribute('updated_at', Carbon::parse('2024-02-03 04:05:06', 'UTC'));

    assetModelYaml($model, 'writeMetadataToYaml');

    expect(Yaml::parseFile($this->assetModelRoot.'/yaml/7.yml'))->toBe([
        'id' => 7,
        'container' => 'assets',
        'folder' => 'photos',
        'basename' => 'cat.jpg',
        'filename' => 'cat',
        'extension' => 'jpg',
        'path' => 'photos/cat.jpg',
        'meta' => '{"data":{"alt":"A cat"}}',
        'created_at' => '2024-01-02T03:04:05+00:00',
        'updated_at' => '2024-02-03T04:05:06+00:00',
    ]);
});

it('writes null timestamps for a row without them', function (): void {
    $model = new Asset;
    $model->setAttribute('id', 8);

    assetModelYaml($model, 'writeMetadataToYaml');

    $written = Yaml::parseFile($this->assetModelRoot.'/yaml/8.yml');

    expect($written)->toBeArray()
        ->and(is_array($written) ? [$written['created_at'], $written['updated_at']] : null)->toBe([null, null]);
});

it('writes string meta as a literal block indented two spaces', function (): void {
    $model = new Asset;
    $model->setAttribute('id', 9);
    $model->setAttribute('meta', json_encode("first\nsecond"));

    assetModelYaml($model, 'writeMetadataToYaml');

    expect(File::get($this->assetModelRoot.'/yaml/9.yml'))->toContain("meta: |-\n  first\n  second\n");
});

it('creates a missing nested YAML directory with mode 0755', function (): void {
    $previous = umask(0o022);
    Config::set('asset_metadata.yaml_directory', $this->assetModelRoot.'/yaml/nested/deeper');
    $model = new Asset;
    $model->setAttribute('id', 10);

    try {
        assetModelYaml($model, 'writeMetadataToYaml');
    } finally {
        umask($previous);
    }

    expect(File::exists($this->assetModelRoot.'/yaml/nested/deeper/10.yml'))->toBeTrue();

    // Windows keeps no POSIX mode: it reports 0777 for any directory, so the mode is read on macOS and Linux
    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($this->assetModelRoot.'/yaml/nested/deeper') & 0o777)->toBe(0o755);
    }
});

// --- The constructor and setAttribute() ---------------------------------------------

it('keeps its own connection and table whatever the eloquent driver configures', function (): void {
    config([
        'statamic.eloquent-driver.table_prefix' => 'prefixed_',
        'statamic.eloquent-driver.connection' => 'sqlite',
    ]);

    $model = new Asset;

    expect($model->getConnectionName())->toBe('asset_metadata')
        ->and($model->getTable())->toBe('assets_meta');
});

it('decodes a JSON string assigned to meta or data', function (string $key): void {
    $model = new Asset;
    $model->setAttribute($key, '{"alt":"A cat"}');

    expect($model->getAttribute($key))->toBe(['alt' => 'A cat']);
})->with(['meta', 'data']);

it('leaves the YAML dual-write on by default outside the test suite', function (): void {
    expect((new ReflectionProperty(Asset::class, 'skipYamlSync'))->getDefaultValue())->toBeFalse();
});
