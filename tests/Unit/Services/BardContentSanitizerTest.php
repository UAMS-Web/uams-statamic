<?php

declare(strict_types=1);

use App\Services\BardContentSanitizer;
use Symfony\Component\Yaml\Yaml;

covers(BardContentSanitizer::class);

/**
 * Behavior of BardContentSanitizer (app/Services/BardContentSanitizer.php): the raw-file
 * methods, which find and quote unquoted separators and `\_` text values in a YAML file's
 * text. `SanitizeBardContent` and `BardContentSanitizerServiceProvider` call them.
 *
 * Mutation (#931, measured on #1341: run 47118289444, Linux). Every survivor and every
 * uncovered mutant of that record is killed below or was removed with the code it
 * targeted. Nothing carries `@pest-mutate-ignore`. `sanitize()`, which quoted the text
 * nodes of a Bard array, was deleted with its tests when its last caller, the importer,
 * stopped using it (#2846).
 *
 * @command  php artisan test --compact tests/Unit/Services/BardContentSanitizerTest.php
 */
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
