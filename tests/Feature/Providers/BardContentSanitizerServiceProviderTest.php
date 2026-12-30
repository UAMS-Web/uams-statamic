<?php

declare(strict_types=1);

use App\Providers\BardContentSanitizerServiceProvider;
use App\Services\BardContentSanitizer;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Facades\YAML;
use Tests\TestCase;

uses(TestCase::class);

/**
 * What `App\Providers\BardContentSanitizerServiceProvider` registers: the sanitizer
 * singleton, and the `EntrySaved` listener that repairs a saved entry file the YAML
 * parser refuses (UAMS-Web/uams-statamic#869, #2547).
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

it('repairs a saved entry file the parser refuses', function (): void {
    // The second colon is what the parser refuses in an unquoted value
    $path = $this->entryFiles.'/entry.md';
    File::put($path, "text: a\\_b: c\n");

    bardSanitizerProviderSave($path);

    expect(File::get($path))->toBe("text: \"a\\_b: c\"\n")
        ->and(YAML::parse(File::get($path)))->toBe(['text' => "a\u{A0}b: c"]);
});

it('leaves a saved entry file the repair cannot make readable alone', function (): void {
    $raw = "text: a\\_b: c\ntitle: d: e\n";
    $path = $this->entryFiles.'/entry.md';
    File::put($path, $raw);

    bardSanitizerProviderSave($path);

    expect(File::get($path))->toBe($raw);
});

it('leaves a file Statamic wrote as it is, byte for byte', function (string $text): void {
    $path = $this->entryFiles.'/entry.md';
    $raw = YAML::dumpFrontMatter(['title' => 'Enterprise', 'log' => [['type' => 'text', 'text' => $text]]]);
    File::put($path, $raw);

    bardSanitizerProviderSave($path);

    expect(File::get($path))->toBe($raw);
})->with([
    'dots' => ['...'],
    'dashes' => ['---'],
    'four dots' => ['....'],
    'dots before a word' => ['...continued'],
    'a real non-breaking space' => ["a\u{A0}b"],
    'a backslash and an underscore the editor typed' => ['a\_b'],
    'the same beside a space and a quote' => ["it's a\\_b: c"],
    'lines of text that look like the key' => ["Captain's log\ntext: ...\ntext: a\\_b\n"],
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
