<?php

declare(strict_types=1);

use App\Support\Typography\QuoteCurler;

covers(QuoteCurler::class);

// Each expected text is what WordPress's own wptexturize() gives for the same input
it('curls quotes as WordPress does', function (string $typed, string $printed): void {
    expect(QuoteCurler::curl($typed))->toBe($printed);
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
    'two measures and no period' => ['"a 5" by 6"', '“a 5″ by 6”'],
]);

it('leaves text without a quote as it is', function (string $text): void {
    expect(QuoteCurler::curl($text))->toBe($text);
})->with([
    'plain text' => ['Heart & vascular -- care...'],
    'quotes that are curled already' => ['“Women’s”'],
    'entities' => ['a &amp; b &lt;c&gt;'],
    'empty text' => [''],
]);

it('leaves text that is not valid UTF-8 as it is', function (): void {
    expect(QuoteCurler::curl("Women's \xB1"))->toBe("Women's \xB1")
        ->and(QuoteCurler::curl("a \"b\" \xB1"))->toBe("a \"b\" \xB1");
});
