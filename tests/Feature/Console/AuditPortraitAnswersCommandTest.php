<?php

declare(strict_types=1);

use App\Console\Commands\AuditPortraitAnswers;
use App\Statamic\Eloquent\Assets\Asset;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\AssetContainer;
use Tests\TestCase;

uses(TestCase::class);

covers(AuditPortraitAnswers::class);

/**
 * @command  php artisan test --compact tests/Feature/Console/AuditPortraitAnswersCommandTest.php
 */
beforeEach(function (): void {
    Storage::fake('portraits');
    Storage::fake('portraits_wide');
    Queue::fake();
});

/**
 * Store a portrait with the given answers, without validating them, as an import does.
 *
 * @param  array<string, mixed>  $data
 */
function answeredPortrait(string $handle, string $path, array $data): void
{
    Storage::disk($handle)->put($path, 'x');

    $container = mustBe(StatamicAssetContainer::class, AssetContainer::find($handle), 'the container');
    $asset = mustBe(Asset::class, $container->makeAsset($path), 'the new asset');
    $asset->data($data);
    $asset->saveQuietly();
}

/**
 * Run the report and return what it printed.
 */
function portraitReport(int $exit = 0): string
{
    expect(Artisan::call('portraits:audit-answers'))->toBe($exit);

    return Artisan::output();
}

it('lists what each portrait lacks, in both containers', function (): void {
    answeredPortrait('portraits', 'imported.jpg', []);
    answeredPortrait('portraits_wide', 'wide.jpg', ['date_taken' => '2024-05-01', 'studio_query' => false]);

    expect(portraitReport())
        ->toContain('portraits::imported.jpg: date_taken, studio_query, direction_query')
        ->not->toContain('background_query')
        ->toContain('portraits_wide::wide.jpg: direction_query')
        ->toContain('2 of 2 portraits are missing answers.');
});

it('asks the background question only of a studio portrait, and takes "no" for an answer', function (): void {
    $answers = ['date_taken' => '2024-05-01', 'direction_query' => false];
    answeredPortrait('portraits', 'studio.jpg', [...$answers, 'studio_query' => true]);
    answeredPortrait('portraits', 'white.jpg', [...$answers, 'studio_query' => true, 'background_query' => false]);
    answeredPortrait('portraits_wide', 'outside.jpg', [...$answers, 'studio_query' => false]);

    expect(portraitReport())
        ->toContain('portraits::studio.jpg: background_query')
        ->not->toContain('white.jpg')
        ->not->toContain('outside.jpg')
        ->toContain('1 of 3 portraits are missing answers.');
});

it('counts an empty text answer as none, and passes over a file that is not an image', function (): void {
    answeredPortrait('portraits', 'empty.jpg', ['date_taken' => '', 'studio_query' => false, 'direction_query' => true]);
    Storage::disk('portraits')->put('notes.txt', 'x');

    expect(portraitReport())
        ->toContain('portraits::empty.jpg: date_taken')
        ->not->toContain('notes.txt')
        ->toContain('1 of 1 portraits are missing answers.');
});

it('fails, naming the container, when one does not exist', function (): void {
    answeredPortrait('portraits', 'imported.jpg', []);
    $portraits = AssetContainer::find('portraits');
    AssetContainer::shouldReceive('find')->with('portraits')->andReturn($portraits);
    AssetContainer::shouldReceive('find')->with('portraits_wide')->andReturnNull();

    expect(portraitReport(1))
        ->toContain('1 of 1 portraits are missing answers.')
        ->toContain('portraits_wide');
});
