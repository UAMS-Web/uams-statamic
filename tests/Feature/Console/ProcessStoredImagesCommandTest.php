<?php

declare(strict_types=1);

use App\Console\Commands\ProcessStoredImages;
use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Statamic\Eloquent\Assets\Asset;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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
    Config::set('image_optimization.program_directory', storage_path('framework/testing/no-programs'));
});

/**
 * Store a JPEG that carries a private comment, and return its asset.
 */
function storedImage(string $path): Asset
{
    $image = new Imagick;
    $image->newPseudoImage(80, 60, 'plasma:red-blue');
    $image->setImageFormat('jpeg');
    $image->setImageCompressionQuality(80);
    $image->setImageProperty('comment', 'SECRET-COMMENT');
    Storage::disk('images')->put($path, $image->getImageBlob());

    /** @var Asset $asset */
    $asset = AssetContainer::find('images')->makeAsset($path);
    $asset->saveQuietly();

    return $asset;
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
    $asset = storedImage('stored/one.jpg');
    storedImageDetails(['credit' => 'Nyota Uhura']);
    $before = Storage::disk('images')->get('stored/one.jpg');
    Glide::spy();

    pendingArtisan('assets:process-images')
        ->expectsOutputToContain('images::stored/one.jpg: cleaned')
        ->expectsOutputToContain('Would change 1 of 1 images')
        ->assertSuccessful();

    expect(Storage::disk('images')->get('stored/one.jpg'))->toBe($before)
        ->and(AssetFacade::find($asset->id())->get('credit'))->toBeNull();
    Glide::shouldNotHaveReceived('clearAsset');
});

it('copies the details, stores the clean file and drops the resized copies with --write', function (): void {
    $asset = storedImage('stored/one.jpg');
    storedImageDetails(['credit' => 'Nyota Uhura']);
    Glide::spy();

    pendingArtisan('assets:process-images', ['--write' => true])
        ->expectsOutputToContain('copies credit')
        ->expectsOutputToContain('Changed 1 of 1 images')
        ->assertSuccessful();

    expect(Storage::disk('images')->get('stored/one.jpg'))->not->toContain('SECRET')
        ->and(AssetFacade::find($asset->id())->get('credit'))->toBe('Nyota Uhura');
    Glide::shouldHaveReceived('clearAsset')->once();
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

it('goes on past an image it cannot read, and reports the failure', function (): void {
    storedImage('stored/a-broken.jpg');
    storedImage('stored/b-good.jpg');
    storedImageDetails([]);
    Storage::disk('images')->put('stored/a-broken.jpg', 'not an image');

    // Take the file away altogether, which no step can work around
    storedImage('stored/c-missing.jpg');
    Storage::disk('images')->delete('stored/c-missing.jpg');

    pendingArtisan('assets:process-images', ['--write' => true])
        ->expectsOutputToContain('images::stored/c-missing.jpg')
        ->expectsOutputToContain('images::stored/b-good.jpg: cleaned')
        ->assertFailed();

    expect(Storage::disk('images')->get('stored/a-broken.jpg'))->toBe('not an image')
        ->and(Storage::disk('images')->get('stored/b-good.jpg'))->not->toContain('SECRET');
});
