<?php

declare(strict_types=1);

use App\Support\WordPressImportRun;
use Tests\TestCase;

uses(TestCase::class);

covers(WordPressImportRun::class);

beforeEach(function (): void {
    $this->originalArgv = $_SERVER['argv'] ?? null;
});

afterEach(function (): void {
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), null);

    if ($this->originalArgv === null) {
        unset($_SERVER['argv']);
    } else {
        $_SERVER['argv'] = $this->originalArgv;
    }
});

it('recognizes the import command and nothing else', function (mixed $argv, bool $expected): void {
    $_SERVER['argv'] = $argv;

    expect(WordPressImportRun::isCurrentProcess())->toBe($expected);
})->with([
    'artisan' => [['artisan', 'statamic:import:wordpress', 'export.xml'], true],
    'please' => [['please', 'import:wordpress'], true],
    'after a value that is not text' => [[1, 'import:wordpress'], true],
    'the scheduler' => [['artisan', 'schedule:run'], false],
    'another import' => [['artisan', 'listings-management:import-reviews'], false],
    'only a value that is not text' => [[1], false],
    'no arguments' => [[], false],
    'arguments that are not a list' => ['import:wordpress', false],
]);

it('answers no when the process has no arguments at all', function (): void {
    unset($_SERVER['argv']);

    expect(WordPressImportRun::isCurrentProcess())->toBeFalse();
});

it('never reads a web request as the import, whatever its arguments say', function (): void {
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), false);
    $_SERVER['argv'] = ['artisan', 'import:wordpress'];

    expect(WordPressImportRun::isCurrentProcess())->toBeFalse();
});
