<?php

declare(strict_types=1);

// cspell:ignore IMGTYPE

use App\Console\Commands\ProcessStoredImages;
use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Services\Assets\StoredImageProcessor;
use App\Statamic\Eloquent\Assets\Asset;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Glide;
use Tests\TestCase;

uses(TestCase::class);

covers(ProcessStoredImages::class);

/**
 * The images are stored without an upload, as they were before uploads were processed.
 *
 * @command  php artisan test --compact tests/Feature/Console/ProcessStoredImagesCommandTest.php
 */
beforeEach(function (): void {
    Storage::fake('images');
    Queue::fake();

    // Look at one container, and run no program, so the result is the same on every machine
    Config::set('image_optimization.containers', ['images']);
    Config::set('image_optimization.program_directory', base_path('no-such-directory'));
});

/**
 * Store a JPEG that carries a private comment.
 *
 * @param  string  $path  Where to store it.
 * @param  Closure(Imagick): void|null  $change  Changes the image before it is stored.
 * @param  array{int, int}  $size  Its width and height.
 */
function storedImage(string $path, ?Closure $change = null, array $size = [80, 60]): void
{
    $image = new Imagick;
    $image->newPseudoImage($size[0], $size[1], 'plasma:red-blue');
    $image->setImageFormat('jpeg');
    $image->setImageCompressionQuality(80);
    $image->setImageProperty('comment', 'SECRET-COMMENT');

    if ($change instanceof Closure) {
        $change($image);
    }

    Storage::disk('images')->put($path, $image->getImageBlob());

    $container = mustBe(StatamicAssetContainer::class, AssetContainer::find('images'), 'the images container');
    $asset = mustBe(Asset::class, $container->makeAsset($path), 'the new asset');
    $asset->saveQuietly();
}

/**
 * The credit saved on the asset the tests look at.
 */
function storedCredit(): mixed
{
    return mustBe(Asset::class, AssetFacade::find('images::stored/one.jpg'), 'the stored asset')->get('credit');
}

/**
 * Stand in for the class that reads the details to copy.
 *
 * @param  array<string, string>  $updates  What it finds the first time. It finds nothing later.
 */
function storedImageDetails(array $updates): void
{
    test()->mock(EmbeddedImageDetailsCopier::class)
        ->shouldReceive('updatesFor')
        ->andReturn($updates, []);
}

it('prints what would change, and changes nothing without --write', function (): void {
    storedImage('stored/one.jpg');
    storedImageDetails(['credit' => 'Nyota Uhura']);
    $before = Storage::disk('images')->get('stored/one.jpg');
    $glide = Glide::spy();

    pendingArtisan('assets:process-images')
        ->expectsOutputToContain('images::stored/one.jpg: cleaned')
        ->expectsOutputToContain('Would change 1 of 1 images')
        ->assertSuccessful();

    expect(Storage::disk('images')->get('stored/one.jpg'))->toBe($before)
        ->and(storedCredit())->toBeNull();
    $glide->shouldNotHaveReceived('clearAsset');
});

it('copies the details, stores the clean file and drops the resized copies with --write', function (): void {
    storedImage('stored/one.jpg');
    storedImageDetails(['credit' => 'Nyota Uhura']);
    $glide = Glide::spy();

    pendingArtisan('assets:process-images', ['--write' => true])
        ->expectsOutputToContain('copies credit')
        ->expectsOutputToContain('Changed 1 of 1 images')
        ->assertSuccessful();

    expect(Storage::disk('images')->get('stored/one.jpg'))->not->toContain('SECRET')
        ->and(storedCredit())->toBe('Nyota Uhura');
    $glide->shouldHaveReceived('clearAsset')->once();
});

it('ends an image\'s line at its new size when no details are copied', function (): void {
    storedImage('stored/one.jpg');
    storedImageDetails([]);

    Artisan::call('assets:process-images');

    expect(Artisan::output())->toMatch('/images::stored\/one\.jpg: cleaned, [\d.,]+ K?B to [\d.,]+ K?B\R/');
});

it('changes nothing the second time', function (): void {
    storedImage('stored/one.jpg');
    storedImageDetails(['credit' => 'Nyota Uhura']);

    pendingArtisan('assets:process-images', ['--write' => true])->assertSuccessful();
    $stored = Storage::disk('images')->get('stored/one.jpg');

    pendingArtisan('assets:process-images', ['--write' => true])
        ->expectsOutputToContain('Changed 0 of 1 images')
        ->assertSuccessful();

    expect(Storage::disk('images')->get('stored/one.jpg'))->toBe($stored);
});

it('goes on past an image that fails, and reports the failure', function (): void {
    storedImage('stored/a-first.jpg');
    storedImage('stored/b-second.jpg');
    $this->mock(EmbeddedImageDetailsCopier::class)
        ->shouldReceive('updatesFor')
        ->andReturnUsing(fn (Asset $asset): array => $asset->path() === 'stored/a-first.jpg'
            ? throw new RuntimeException('The warp core is offline.')
            : []);

    pendingArtisan('assets:process-images', ['--write' => true])
        ->expectsOutputToContain('images::stored/a-first.jpg: The warp core is offline.')
        ->expectsOutputToContain('images::stored/b-second.jpg: cleaned')
        ->expectsOutputToContain('1 images could not be processed.')
        ->assertFailed();

    expect(Storage::disk('images')->get('stored/a-first.jpg'))->toContain('SECRET')
        ->and(Storage::disk('images')->get('stored/b-second.jpg'))->not->toContain('SECRET');
});

it('reduces a large picture without color or a color profile that was stored at its full size', function (): void {
    Config::set('image_reduction.width', 200);
    Config::set('image_reduction.height', 150);
    Glide::spy();
    storedImage('stored/one.jpg', function (Imagick $image): void {
        $image->setImageType(Imagick::IMGTYPE_GRAYSCALE);
    }, [400, 300]);
    storedImageDetails([]);

    pendingArtisan('assets:process-images', ['--write' => true])
        ->expectsOutputToContain('images::stored/one.jpg: reduced')
        ->assertSuccessful();

    $stored = getimagesizefromstring((string) Storage::disk('images')->get('stored/one.jpg'));

    expect(array_slice((array) $stored, 0, 2))->toBe([200, 150]);
});

it('finds an image that has no record, and passes over other files', function (): void {
    storedImage('stored/one.jpg');
    Storage::disk('images')->copy('stored/one.jpg', 'stored/unrecorded.jpg');
    Storage::disk('images')->put('stored/notes.txt', 'Captain\'s log');
    storedImageDetails([]);

    pendingArtisan('assets:process-images')
        ->expectsOutputToContain('images::stored/unrecorded.jpg: cleaned')
        ->expectsOutputToContain('Would change 2 of 2 images')
        ->assertSuccessful();
});

it('prints each change and the total space saved', function (bool $write, string $total): void {
    storedImage('stored/a.jpg');
    storedImage('stored/b.jpg');
    storedImage('stored/c.jpg');
    Glide::spy();

    // Give each image its own outcome. The last one needs nothing, but its program was stopped
    $outcomes = [
        'stored/a.jpg' => ['before' => 900, 'after' => 800, 'changes' => ['reduced', 'cleaned'], 'copied' => ['credit', 'caption'], 'stopped' => [], 'error' => null],
        'stored/b.jpg' => ['before' => 5632, 'after' => 5582, 'changes' => [], 'copied' => ['credit'], 'stopped' => [], 'error' => null],
        'stored/c.jpg' => ['before' => 700, 'after' => 700, 'changes' => [], 'copied' => [], 'stopped' => ['optipng'], 'error' => null],
    ];
    $processor = $this->mock(StoredImageProcessor::class);
    $processor->shouldReceive('handles')->andReturnTrue();
    $processor->shouldReceive('process')->times(3)->andReturnUsing(fn (Asset $asset, bool $store): array => $store === $write
        ? $outcomes[mustBeString($asset->path(), 'the path')]
        : throw new RuntimeException('The image was stored when it should not be, or not when it should.'));

    // A container the site does not have comes first, and is passed over
    Config::set('image_optimization.containers', ['no-such-container', 'images']);

    $status = Artisan::call('assets:process-images', ['--write' => $write]);

    expect($status)->toBe(0)
        ->and(explode("\n", str_replace("\r", '', trim(Artisan::output(), "\r\n"))))->toBe([
            '  images::stored/a.jpg: reduced, cleaned, 900.0 B to 800.0 B, copies credit, caption',
            '  images::stored/b.jpg: file unchanged, 5.5 KB to 5.5 KB, copies credit',
            '  images::stored/c.jpg: optipng took too long and was stopped, so the file can be larger than it needs to be',
            $total,
        ]);
})->with([
    'preview' => [false, 'Would change 2 of 3 images, 150.0 B smaller in all. Nothing was stored. Run it with --write to store the changes.'],
    'write' => [true, 'Changed 2 of 3 images, 150.0 B smaller in all.'],
]);
