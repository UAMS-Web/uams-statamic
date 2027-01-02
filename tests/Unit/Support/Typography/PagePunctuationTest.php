<?php

declare(strict_types=1);

use App\Support\Typography\PagePunctuation;

covers(PagePunctuation::class);

it('sets only the text of the places in its list', function (string $html, string $printed): void {
    $quotes = new PagePunctuation([
        'h1' => true,
        '.body' => true,
        '.block' => false,
        'div.block.rich' => true,
        '.list .item a' => true,
        'a.raw' => false,
        '.#news h3' => true,
    ]);

    expect($quotes->set($html))->toBe($printed);
})->with([
    'an element in no place' => ["<p>It's</p>", "<p>It's</p>"],
    'text outside every element' => ["It's <h1>it's</h1> it's", "It's <h1>it’s</h1> it's"],
    'a tag' => ["<H1>It's</H1>", '<H1>It’s</H1>'],
    'a class among others' => ["<div class=\"a body b\">It's</div>", '<div class="a body b">It’s</div>'],
    'a class in single quotes' => ["<div id=x class='body'>It's</div>", "<div id=x class='body'>It’s</div>"],
    'a class in no quotes' => ["<div class=body id=x>It's</div>", '<div class=body id=x>It’s</div>'],
    'part of a class name' => ["<div class=\"body-x\">It's</div>", "<div class=\"body-x\">It's</div>"],
    'an element inside a place' => ["<div class=\"body\"><p><b>It's</b></p></div>", '<div class="body"><p><b>It’s</b></p></div>'],
    'a place inside another' => [
        "<div class=\"body\">It's <div class=\"block\">it's <div class=\"rich block\">it's</div> it's</div> it's</div>",
        "<div class=\"body\">It’s <div class=\"block\">it's <div class=\"rich block\">it’s</div> it's</div> it’s</div>",
    ],
    'the tag of a place' => ["<p class=\"block rich\">It's</p>", "<p class=\"block rich\">It's</p>"],
    'an element inside the elements it names' => ["<ul class=\"list\"><li class=\"item\"><p><a>It's</a> it's</p></li></ul>", "<ul class=\"list\"><li class=\"item\"><p><a>It’s</a> it's</p></li></ul>"],
    'an element inside only one of them' => ["<li class=\"item\"><a>It's</a></li>", "<li class=\"item\"><a>It's</a></li>"],
    'the elements it names in another order' => ["<li class=\"item\"><ul class=\"list\"><a>It's</a></ul></li>", "<li class=\"item\"><ul class=\"list\"><a>It's</a></ul></li>"],
    'an element in two places' => ["<div class=\"list\"><div class=\"item\"><a class=\"raw\">It's</a></div></div>", "<div class=\"list\"><div class=\"item\"><a class=\"raw\">It's</a></div></div>"],
    'an element in two places, by class' => ["<div class=\"block body\">It's</div>", "<div class=\"block body\">It's</div>"],
    'an element inside an id' => ["<div class=\"x\" id=\"news\"><h3>It's</h3> it's</div>", "<div class=\"x\" id=\"news\"><h3>It’s</h3> it's</div>"],
    'an id that is only a class' => ["<div class=\"news\"><h3>It's</h3></div>", "<div class=\"news\"><h3>It's</h3></div>"],
    'an id in the name of another attribute' => ["<div data-id=\"news\"><h3>It's</h3></div>", "<div data-id=\"news\"><h3>It's</h3></div>"],
    'an element with no end tag' => ["<div class=\"body\">It's<br>it's<img src=\"a\" alt=\"It's\"> it's</div>it's", "<div class=\"body\">It’s<br>it’s<img src=\"a\" alt=\"It's\"> it’s</div>it's"],
    'an element inside a place that it is also a part of' => ["<div class=\"block rich\"><p class=\"block\">It's</p></div>", "<div class=\"block rich\"><p class=\"block\">It's</p></div>"],
    'a drawing that is a place itself' => ["<svg class=\"body\"><g></g></svg>It's", "<svg class=\"body\"><g></g></svg>It's"],
    'an end tag left out' => ["<div class=\"body\"><p>It's</div>it's", "<div class=\"body\"><p>It’s</div>it's"],
    'an end tag with no start' => ["<div class=\"body\"></p>It's</div>", '<div class="body"></p>It’s</div>'],
]);

it('does not wait for the end of an element that has no end tag', function (string $tag): void {
    $page = "<{$tag} class=\"body\">It's";

    expect(new PagePunctuation(['.body' => true])->set($page))->toBe($page);
})->with(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);

it('leaves a page it cannot read as it is', function (): void {
    $limits = ['pcre.jit' => ini_set('pcre.jit', '0'), 'pcre.backtrack_limit' => ini_set('pcre.backtrack_limit', '1')];

    try {
        $page = new PagePunctuation(['.body' => true])->set("<div class=\"body\">It's</div>");
    } finally {
        foreach ($limits as $name => $limit) {
            ini_set($name, (string) $limit);
        }
    }

    expect($page)->toBe("<div class=\"body\">It's</div>");
});

it('leaves what is not page text', function (string $inside): void {
    $quotes = new PagePunctuation(['.body' => true]);

    expect($quotes->set("<div class=\"body\">{$inside} it's</div>"))->toBe("<div class=\"body\">{$inside} it’s</div>");
})->with([
    'an attribute' => ['<a href="/it\'s" title=\'"a" > b\'>x</a>'],
    'a comment' => ["<!-- it's <p> -->"],
    'a script' => ["<script type=\"application/ld+json\">{\"name\": \"It's <p>\"}</script>"],
    'a style' => ["<style>a::after { content: '<'; }</style>"],
    'a form text box' => ["<textarea>it's</textarea>"],
    'code' => ["<code>it's <b>it's</b></code>"],
    'preformatted text' => ["<pre>it's</pre>"],
    'a drawing' => ["<svg><title>it's</title></svg>"],
]);

it('reads the whole page', function (): void {
    $page = "<!doctype html>\n<html><head><title>It's</title></head><body class=\"body\">1 < 2, it's</body></html>\n";

    expect(new PagePunctuation(['.body' => true])->set($page))->toBe(str_replace("2, it's", '2, it’s', $page))
        ->and(new PagePunctuation([])->set($page))->toBe($page)
        ->and(new PagePunctuation(['h1' => true])->set(''))->toBe('');
});
