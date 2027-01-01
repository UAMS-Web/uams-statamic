<?php

declare(strict_types=1);

use App\Services\BardContentSanitizer;
use Symfony\Component\Yaml\Yaml;

covers(BardContentSanitizer::class);

/**
 * Behavior of BardContentSanitizer (app/Services/BardContentSanitizer.php), both halves:
 *
 * - `sanitize()` and the private methods under it, which take a Bard node list and quote
 *   text nodes that are, start with or end with a YAML separator (`...`, `---`).
 *   Nothing calls it since `UAMS-Web/aether-wordpress-importer` 0.60.2, whose imported
 *   text reaches Statamic as it is (UAMS-Web/aether-wordpress-importer#1344).
 * - The three raw-file methods, which find and quote unquoted separators and `\_` text
 *   values in a YAML file's text. `SanitizeBardContent` and
 *   `BardContentSanitizerServiceProvider` call them.
 *
 * Mutation (#931, measured on #1341: run 47118289444, Linux). Every survivor and every
 * uncovered mutant of that record is killed below or was removed with the code it
 * targeted. Nothing carries `@pest-mutate-ignore`:
 *
 * - `needsSanitization()` and `containsYamlSeparatorsInArray()` were deleted: no caller in
 *   this repository or in the importer, the only other repository naming the class.
 * - In `escapeYamlSeparators()`, the already-quoted early return and the exact-match
 *   early return were removed as redundant, with the `?string` parameter and its null
 *   coalesce, since the one caller passes a string. A value that starts and ends with a
 *   quote cannot start or end with a separator, and an exact separator starts with
 *   itself, so the start-or-end loop gives the same output for both. Their mutants were
 *   equivalent. The rows "leaves already-quoted text alone" and "quotes an exact
 *   separator" pin that output across the change.
 *
 * @command  php artisan test --compact tests/Unit/Services/BardContentSanitizerTest.php
 */

/**
 * A Bard text node.
 *
 * @return array{type: string, text: mixed}
 */
function bardSanitizerTextNode(mixed $text): array
{
    return ['type' => 'text', 'text' => $text];
}

it('returns null and an empty list unchanged', function (): void {
    $sanitizer = new BardContentSanitizer;

    expect($sanitizer->sanitize(null))->toBeNull()
        ->and($sanitizer->sanitize([]))->toBe([]);
});

it('quotes a text node that is, starts with or ends with a separator', function (string $text, string $expected): void {
    expect((new BardContentSanitizer)->sanitize([bardSanitizerTextNode($text)]))
        ->toBe([bardSanitizerTextNode($expected)]);
})->with([
    'quotes an exact separator: dots' => ['...', "'...'"],
    'quotes an exact separator: dashes' => ['---', "'---'"],
    'starts with dots' => ['... and more', "'... and more'"],
    'ends with dots' => ['and more ...', "'and more ...'"],
    'starts with dashes' => ['--- and more', "'--- and more'"],
    'ends with dashes' => ['and more ---', "'and more ---'"],
    'leading whitespace before a separator' => ['  --- x', "'  --- x'"],
    'trailing whitespace after a separator' => ['x ...  ', "'x ...  '"],
]);

it('leaves text without a separator at either end alone', function (string $text): void {
    expect((new BardContentSanitizer)->sanitize([bardSanitizerTextNode($text)]))
        ->toBe([bardSanitizerTextNode($text)]);
})->with([
    'plain text' => ['hello'],
    'a separator in the middle' => ['a ... b --- c'],
    'empty text' => [''],
    'leaves already-quoted text alone: single quotes' => ["'...'"],
    'leaves already-quoted text alone: double quotes' => ['"--- x"'],
]);

it('quotes text nodes nested inside other nodes', function (): void {
    $content = [[
        'type' => 'paragraph',
        'attrs' => ['textAlign' => 'left'],
        'content' => [
            bardSanitizerTextNode('plain'),
            ['type' => 'bulletList', 'content' => [bardSanitizerTextNode('---')]],
        ],
    ]];

    expect((new BardContentSanitizer)->sanitize($content))->toBe([[
        'type' => 'paragraph',
        'attrs' => ['textAlign' => 'left'],
        'content' => [
            bardSanitizerTextNode('plain'),
            ['type' => 'bulletList', 'content' => [bardSanitizerTextNode("'---'")]],
        ],
    ]]);
});

it('passes a non-array item through and goes on to the items after it', function (): void {
    expect((new BardContentSanitizer)->sanitize(['raw', bardSanitizerTextNode('...')]))
        ->toBe(['raw', bardSanitizerTextNode("'...'")]);
});

it('only quotes the text of a node whose type is text', function (array $node): void {
    expect((new BardContentSanitizer)->sanitize([$node]))->toBe([$node]);
})->with([
    'another type with a text key' => [['type' => 'paragraph', 'text' => '---']],
    'no type' => [['text' => '---']],
    'a text node with no text key' => [['type' => 'text']],
    'content that is not an array' => [['type' => 'paragraph', 'content' => '---']],
]);

it('coerces a text value that is not a string', function (mixed $text, string $expected): void {
    expect((new BardContentSanitizer)->sanitize([bardSanitizerTextNode($text)]))
        ->toBe([bardSanitizerTextNode($expected)]);
})->with([
    'null becomes empty' => [null, ''],
    'an integer becomes its digits' => [5, '5'],
    'true becomes 1' => [true, '1'],
    'an array becomes empty' => [[['x']], ''],
]);

it('finds an unquoted separator in a raw file', function (string $content, bool $expected): void {
    expect((new BardContentSanitizer)->containsYamlSeparatorsInRawFile($content))->toBe($expected);
})->with([
    'dots' => ["        text: ...\n", true],
    'dashes' => ["        text: ---\n", true],
    'quoted dots' => ["        text: '...'\n", false],
    'no separator' => ["        text: hello\n", false],
    'dots on a list item' => ["      - text: ...\n", true],
    'dots with spaces after them' => ["        text: ...  \n", true],
    'dots on a line that ends in a carriage return' => ["        text: ...\r\n", true],
    // Only a separator that is the whole value needs quotes (#2547)
    'four dots' => ["        text: ....\n", false],
    'dots before a word' => ["        text: ...continued\n", false],
    'dashes before a word' => ["        text: ---continued\n", false],
    // A key that only ends in `text` is not a Bard text node's own key (#2164)
    'dots on alt_text' => ["        alt_text: ...\n", false],
    'dots on context' => ["        context: ...more\n", false],
    'dashes on subtext' => ["        subtext: ---\n", false],
]);

it('finds a text value holding a non-breaking space escape', function (string $content, bool $expected): void {
    expect((new BardContentSanitizer)->containsUnquotedNbspTextInRawFile($content))->toBe($expected);
})->with([
    'unquoted' => ["        text: \\_and\\_\n", true],
    'single-quoted' => ["        text: '\\_and '\n", true],
    'double-quoted' => ["        text: \"\\_and\"\n", false],
    'no escape' => ["        text: and\n", false],
    'unquoted on alt_text' => ["        alt_text: \\_and\n", false],
    // The value has to stand on the key's own line (#2547)
    'unquoted in a group under text' => ["text:\n  foo: a\\_b\n", false],
    'single-quoted on the line after text' => ["text:\n  'a\\_b'\n", false],
    'single-quoted on context' => ["        context: '\\_and '\n", false],
]);

it('quotes separators and escaped text in a raw file', function (string $content, string $expected): void {
    expect((new BardContentSanitizer)->sanitizeRawFileContent($content))->toBe($expected);
})->with([
    'dots' => ["        text: ...\n", "        text: '...'\n"],
    'dashes' => ["        text: ---\n", "        text: '---'\n"],
    'single-quoted with a doubled quote' => ["        text: 'it''s \\_x'\n", "        text: \"it's \\_x\"\n"],
    'single-quoted with a double quote' => ["        text: 'say \"hi\" \\_'\n", "        text: \"say \\\"hi\\\" \\_\"\n"],
    'unquoted with trailing spaces' => ["        text: \\_and\\_   \n", "        text: \"\\_and\\_\"\n"],
    'unquoted with a double quote' => ["        text: say \"hi\" \\_x\n", "        text: \"say \\\"hi\\\" \\_x\"\n"],
    'nothing to change' => ["        text: hello\n", "        text: hello\n"],
    'dots on a list item' => ["      - text: ...\n", "      - text: '...'\n"],
    'dots on a line that ends in a carriage return' => ["        text: ...\r\n", "        text: '...'\r\n"],
    'four dots' => ["        text: ....\n", "        text: ....\n"],
    'dots before a word' => ["        text: ...continued\n", "        text: ...continued\n"],
    'a group under text' => ["text:\n  foo: a\\_b\n", "text:\n  foo: a\\_b\n"],
    'a single-quoted value on the line after text' => ["text:\n  'a\\_b'\n", "text:\n  'a\\_b'\n"],
    'unquoted on a list item' => ["      - text: a\\_b\n", "      - text: \"a\\_b\"\n"],
    // A key that only ends in `text` is left byte-identical, one per pattern (#2164)
    'dots on alt_text' => ["        alt_text: ...\n", "        alt_text: ...\n"],
    'dots on context' => ["        context: ...more\n", "        context: ...more\n"],
    'dashes on subtext' => ["        subtext: ---\n", "        subtext: ---\n"],
    'single-quoted escape on context' => ["        context: 'it''s \\_x'\n", "        context: 'it''s \\_x'\n"],
    'unquoted escape on alt_text' => ["        alt_text: \\_and\\_\n", "        alt_text: \\_and\\_\n"],
    'a text node beside a neighbor' => ["        alt_text: ...\n        text: ...\n", "        alt_text: ...\n        text: '...'\n"],
]);

it('leaves a raw file the YAML parser reads as the same text', function (string $content, string $text): void {
    expect(Yaml::parse((new BardContentSanitizer)->sanitizeRawFileContent($content)))->toBe(['text' => $text]);
})->with([
    'dots' => ["text: ...\n", '...'],
    'dashes' => ["text: ---\n", '---'],
    'four dots' => ["text: ....\n", '....'],
    'dots before a word' => ["text: ...continued\n", '...continued'],
    // The escape becomes a non-breaking space, and any other backslash stays (#2547)
    'single-quoted escape beside a backslash' => ["text: 'C:\\notes\\_x'\n", "C:\\notes\u{A0}x"],
    'unquoted escape beside a backslash' => ["text: a\\dot\\_x\n", "a\\dot\u{A0}x"],
]);
