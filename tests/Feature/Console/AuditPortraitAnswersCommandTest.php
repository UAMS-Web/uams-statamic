<?php

declare(strict_types=1);

use App\Console\Commands\AuditPortraitAnswers;
use App\Models\Asset as AssetRow;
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
        ->toMatch('/^2 of 2 portraits are missing answers\.\R/m');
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

it('asks a studio portrait the other three questions', function (): void {
    answeredPortrait('portraits', 'studio.jpg', ['studio_query' => true]);

    expect(portraitReport())->toContain('portraits::studio.jpg: date_taken, background_query, direction_query');
});

it('counts an empty text answer as none, and passes over a file that is not an image', function (): void {
    answeredPortrait('portraits', 'empty.jpg', ['date_taken' => '2024-05-01', 'studio_query' => false, 'direction_query' => true]);

    // A save drops an empty text, so write it to the row, as a sync from the metadata files does
    AssetRow::query()->where('path', 'empty.jpg')->update(['meta->data->date_taken' => '']);
    Storage::disk('portraits')->put('notes.txt', 'x');

    expect(portraitReport())
        ->toContain('portraits::empty.jpg: date_taken')
        ->not->toContain('notes.txt')
        ->toContain('1 of 1 portraits are missing answers.');
});

it('fails, naming the container, when one does not exist, and still reads the other', function (string $present, string $absent): void {
    answeredPortrait($present, 'imported.jpg', []);
    $container = AssetContainer::find($present);
    AssetContainer::shouldReceive('find')->with($present)->andReturn($container);
    AssetContainer::shouldReceive('find')->with($absent)->andReturnNull();

    expect(portraitReport(1))
        ->toContain($present.'::imported.jpg: date_taken, studio_query, direction_query')
        ->toMatch('/^1 of 1 portraits are missing answers\.\R/m')
        ->toContain("the container does not exist: {$absent}.");
})->with([
    'the second' => ['portraits', 'portraits_wide'],
    'the first' => ['portraits_wide', 'portraits'],
]);
