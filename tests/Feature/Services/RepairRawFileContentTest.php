<?php

declare(strict_types=1);

use App\Services\BardContentSanitizer;
use Tests\TestCase;

uses(TestCase::class);

covers(BardContentSanitizer::class);

/**
 * `BardContentSanitizer::repairRawFileContent()`, which reads with Statamic's own YAML
 * parser and so needs the application. `tests/Unit/Services/BardContentSanitizerTest.php`
 * covers the methods that do not (#2879).
 *
 * @command  php artisan test --compact tests/Feature/Services/RepairRawFileContentTest.php
 */
it('repairs a raw file that does not parse, and only when that makes it readable', function (string $content, ?string $expected): void {
    expect((new BardContentSanitizer)->repairRawFileContent($content))->toBe($expected);
})->with([
    // The `: ` inside the unquoted text reads as a second key
    'readable once quoted' => ["title: Log\nnode:\n  text: Hours:\\_ 8: 5\n", "title: Log\nnode:\n  text: \"Hours:\\_ 8: 5\"\n"],
    'still broken once quoted' => ["title: [Log\nnode:\n  text: a\\_b\n", null],
    'readable as it is' => ["title: Log\nnode:\n  text: a\\_b\n", null],
]);
