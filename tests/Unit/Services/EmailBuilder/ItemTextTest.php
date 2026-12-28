<?php

declare(strict_types=1);

use App\Services\EmailBuilder\Content\ItemText;

/**
 * The text and addresses a campaign's content item is made of (#2429, #2427).
 *
 * @command php artisan test --compact tests/Unit/Services/EmailBuilder/ItemTextTest.php
 */
covers(ItemText::class);

it('reads saved HTML as one line of plain text', function (mixed $value, string $text): void {
    expect(ItemText::plain($value))->toBe($text);
})->with([
    'text' => ['Warp  core ', 'Warp core'],
    'blocks' => ["<h2>Red</h2><p>alert</p>\n<ul><li>one</li><li>two</li></ul>", 'Red alert one two'],
    'line breaks' => ['a<br>b<BR />c', 'a b c'],
    'inline tags' => ['<em class="x">War</em>p', 'Warp'],
    'a comment' => ["a<!-- <p>hidden\n</p> -->b", 'ab'],
    'a sign that opens no tag' => ['below <140 and a < b', 'below <140 and a < b'],
    'entities' => ['&quot;Kirk&apos;s&quot; &#039;log&#039; &amp;&nbsp;more', '"Kirk\'s" \'log\' & more'],
    'nothing' => [null, ''],
    'a list' => [['a'], ''],
]);

it('cuts a summary to two hundred characters', function (): void {
    expect(ItemText::summary('<p>'.str_repeat('a', 200).'</p>'))->toBe(str_repeat('a', 200))
        ->and(ItemText::summary(str_repeat('a', 201)))->toBe(str_repeat('a', 200).'...');
});

it('accepts only an absolute web address', function (mixed $value, ?string $address): void {
    expect(ItemText::webAddress($value))->toBe($address);
})->with([
    ['https://uams.edu/a', 'https://uams.edu/a'],
    ['HTTP://uams.edu', 'HTTP://uams.edu'],
    ['/a', null],
    ['//uams.edu/a', null],
    ['mailto:kirk@example.test?x=https://uams.edu', null],
    [null, null],
]);

it('reads a field that holds one string or many', function (mixed $value, array $strings): void {
    expect(ItemText::strings($value))->toBe($strings);
})->with([
    'many' => [['a', 'b'], ['a', 'b']],
    'one' => ['a', ['a']],
    'none' => [null, []],
    'some that are not' => [['', 'a', 5, null, 'b'], ['a', 'b']],
]);

it('lists between one and ten, and three when not told', function (mixed $value, int $limit): void {
    expect(ItemText::limit($value))->toBe($limit);
})->with([[null, 3], ['', 3], [-1, 1], [0, 1], [1, 1], ['4', 4], [10, 10], [11, 10]]);
