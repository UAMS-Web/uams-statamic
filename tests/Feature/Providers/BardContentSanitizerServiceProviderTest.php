<?php

declare(strict_types=1);

use App\Providers\BardContentSanitizerServiceProvider;
use App\Services\BardContentSanitizer;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Tests\TestCase;

uses(TestCase::class);

/**
 * What `App\Providers\BardContentSanitizerServiceProvider` registers: the sanitizer
 * singleton, and the `EntrySaved` listener that rewrites a saved entry file whose raw
 * YAML needs quoting (UAMS-Web/uams-statamic#869).
 *
 * The listener runs on a fresh dispatcher holding only this provider's listener, so
 * no other `EntrySaved` listener sees the stand-in entry.
 *
 * @command php artisan test --compact tests/Feature/Providers/BardContentSanitizerServiceProviderTest.php
 */
beforeEach(function (): void {
    $this->entryFiles = storage_path('framework/testing/bard-sanitizer-provider-'.uniqid());
    File::ensureDirectoryExists($this->entryFiles);
});

afterEach(function (): void {
    File::deleteDirectory($this->entryFiles);
});

/**
 * Save an entry whose file is at the given path, through this provider's listener alone.
 */
function bardSanitizerProviderSave(mixed $path): void
{
    $events = new Dispatcher(app());
    Event::swap($events);

    (new BardContentSanitizerServiceProvider(app()))->boot();

    // The event's constructor keys its initiator stack on the root entry's id
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('path')->andReturn($path);
    $entry->shouldReceive('root')->andReturnSelf();
    $entry->shouldReceive('id')->andReturn('bard-sanitizer-provider-entry');

    $events->dispatch(new EntrySaved($entry));
}

it('keeps one sanitizer for the whole application', function (): void {
    expect(app(BardContentSanitizer::class))->toBe(app(BardContentSanitizer::class));
});

it('quotes the raw values a saved entry file needs quoted', function (string $raw, string $sanitized): void {
    $path = $this->entryFiles.'/entry.md';
    File::put($path, $raw);

    bardSanitizerProviderSave($path);

    expect(File::get($path))->toBe($sanitized);
})->with([
    'a YAML document separator' => ["text: ---\n", "text: '---'\n"],
    'an unquoted non-breaking-space marker' => ["text: a\\_b\n", "text: \"a\\_b\"\n"],
]);

it('leaves a saved entry file that needs nothing alone', function (): void {
    $path = $this->entryFiles.'/entry.md';
    File::put($path, "text: plain\n");
    $before = filemtime($path);
    touch($path, $before - 60);

    bardSanitizerProviderSave($path);

    clearstatcache();

    expect(File::get($path))->toBe("text: plain\n")
        ->and(filemtime($path))->toBe($before - 60);
});

it('does nothing for an entry with no file to read', function (mixed $path): void {
    // Reading a missing file would throw, so returning without a throwable is the assertion
    expect(throwableFrom(fn () => bardSanitizerProviderSave($path)))->toBeNull();
})->with([
    'no path' => [null],
    'an empty path' => [''],
    'a path that does not exist' => ['/no/such/entry/file.md'],
]);
