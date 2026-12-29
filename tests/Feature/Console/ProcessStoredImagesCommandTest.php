<?php

declare(strict_types=1);

use App\Console\Commands\ProcessStoredImages;
use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Statamic\Eloquent\Assets\Asset;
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
 */
function storedImage(string $path): void
{
    $image = new Imagick;
    $image->newPseudoImage(80, 60, 'plasma:red-blue');
    $image->setImageFormat('jpeg');
    $image->setImageCompressionQuality(80);
    $image->setImageProperty('comment', 'SECRET-COMMENT');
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
