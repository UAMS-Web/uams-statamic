<?php

declare(strict_types=1);

use App\Support\Typography\TextPunctuation;

covers(TextPunctuation::class);

// Each expected text is what WordPress's own wptexturize() gives for the same input
it('sets punctuation as WordPress does', function (string $typed, string $printed): void {
    expect(TextPunctuation::set($typed))->toBe($printed);
})->with([
    'an apostrophe in a word' => ["Arkansas Children's Hospital", 'Arkansas Children’s Hospital'],
    'an apostrophe at the end of a word' => ["the patients' rooms", 'the patients’ rooms'],
    'an escaped apostrophe' => ['Women&#039;s Health', 'Women’s Health'],
    'every other way to escape one' => ['a&#39;b c&apos;d &quot;e&quot; &#34;f&#34; &#034;g&#034;', 'a’b c’d “e” “f” “g”'],
    'a quotation' => ['She said, "Go home." Then', 'She said, “Go home.” Then'],
    'a quotation in single quotes' => ["the 'best' care", 'the ‘best’ care'],
    'quotation marks inside another pair' => ['"The \'best\' care" here', '“The ‘best’ care” here'],
    'a quotation in parentheses' => ['("Ex")', '(“Ex”)'],
    'a quotation after a hard space' => ["a\u{A0}\"b\"\u{A0}c", "a\u{A0}“b”\u{A0}c"],
    'a quotation after a hard space entity' => ['a&nbsp;"b"&nbsp;c', 'a&nbsp;“b”&nbsp;c'],
    'a quotation between escaped brackets' => ['&lt;"b"&gt;', '&lt;“b”&gt;'],
    'a quote before a space' => ['a " b', 'a ” b'],
    'a single quote that ends nothing' => ['“the ‘rest.\'"', '“the ‘rest.\'”'],
    'a word written with a leading apostrophe' => ["'Twas 'til then", '‘Twas ’til then'],
    'an old pair of typed quotes' => ["``go''", '“go”'],
    'a decade' => ["the '90s", 'the ’90s'],
    'a year that ends a quotation' => ["'class of '99'", '‘class of ’99’'],
    'a year that ends a double quotation' => ['"class of \'99"', '“class of ’99”'],
    'a quoted number' => ['"42" and \'0.5\'', '“42” and ‘0.5’'],
    'feet and inches' => ['6\'2" tall', '6’2″ tall'],
    'feet' => ["a 6' wall", 'a 6′ wall'],
    'inches that close a quotation' => ['"a pipe of 5"', '“a pipe of 5”'],
    'inches inside a quotation' => ['"a 5" pipe" here', '“a 5″ pipe” here'],
    'two measures, the last before a period' => ['"a 5" by 6". Then 7"', '“a 5″ by 6”. Then 7″'],
    'an ellipsis' => ['Wait... and "see..."', 'Wait… and “see…”'],
    'a hyphen between spaces' => ['Home Health - Anadarko', 'Home Health – Anadarko'],
    'a hyphen beside a hard space' => ["a\u{A0}- b&nbsp;-", "a\u{A0}– b&nbsp;–"],
    'a hyphen that starts the text' => ['- first', '– first'],
    'two hyphens between spaces' => ['care -- and more --', 'care — and more —'],
    'two hyphens in a word' => ['3--4 weeks', '3–4 weeks'],
    'three hyphens' => ['care---more', 'care—more'],
    'an encoded domain name' => ['xn--abc - x', 'xn--abc – x'],
    'a size' => ['a 3x5 or 10.5x20 card', 'a 3×5 or 10.5×20 card'],
    'a trademark' => ['Word (tm)', 'Word ™'],
    'a double quote inside a word' => ['a"b', 'a”b'],
    'a quotation, then a measure' => ['"Go" by 5"', '“Go” by 5″'],
    'a quotation that starts with a measure' => ['("5" by 6")', '(“5″ by 6”)'],
    'a quotation of nothing, then a measure, in a text that ends in a digit' => ['"" by 5" of 6', '“” by 5″ of 6'],
    'two measures and no period' => ['"a 5" by 6"', '“a 5″ by 6”'],
]);

it('leaves text with nothing to set as it is', function (string $text): void {
    expect(TextPunctuation::set($text))->toBe($text);
})->with([
    'plain text' => ['Heart & vascular, follow-up. 3 x 5'],
    'quotes that are curled already' => ['“Women’s”'],
    'a hexadecimal number' => ['0x99'],
    'entities' => ['a &amp; b &lt;c&gt;'],
    'empty text' => [''],
]);

it('leaves text that is not valid UTF-8 as it is', function (): void {
    expect(TextPunctuation::set("Women's \xB1"))->toBe("Women's \xB1")
        ->and(TextPunctuation::set("a \"b\" \xB1"))->toBe("a \"b\" \xB1");
});
