<?php

declare(strict_types=1);

use Statamic\Fields\Field;
use Statamic\Fields\Values;
use Statamic\Fieldtypes\Bard;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Guards the Bard Mutator hooks on aether-page-builder's Bard subclass (#1615).
 *
 * Statamic keys fieldtype hooks by the exact class, so the hooks the Bard Mutator
 * registers on `Bard` never run for `aether_article_with_sets`, the fieldtype every
 * page-builder block body uses. Without the root node those hooks inject, the site's
 * html plugins throw on render. `BardMutatorServiceProvider` registers the same hooks
 * on the subclass; this renders a block-body field through it.
 *
 * @command php artisan test --compact tests/Feature/Providers/BardMutatorArticleWithSetsTest.php
 */

/** Render a ProseMirror document through a field of the given fieldtype. */
function renderBardMutatorBody(string $type): string
{
    // A bullet list whose item wraps its text in a paragraph
    $doc = [[
        'type' => 'bulletList',
        'content' => [[
            'type' => 'listItem',
            'content' => [[
                'type' => 'paragraph',
                'content' => [['type' => 'text', 'text' => 'Item']],
            ]],
        ]],
    ], [
        'type' => 'paragraph',
        'content' => [['type' => 'text', 'text' => 'After']],
    ]];

    // Augment through the fieldtype the way a rendered entry does
    $fieldtype = mustBe(Bard::class, (new Field('body', ['type' => $type]))->fieldtype(), 'the Bard fieldtype');
    $value = $fieldtype->augment($doc);

    // A field without sets augments straight to HTML
    if (is_string($value)) {
        return $value;
    }

    // A field with sets augments to chunks; join the text chunks' HTML
    $html = '';
    foreach (is_array($value) ? $value : [] as $chunk) {
        if (! $chunk instanceof Values || $chunk->raw('type') !== 'text') {
            continue;
        }
        $text = $chunk->raw('text');
        $html .= is_string($text) ? $text : '';
    }

    return $html;
}

it('runs the site mutator plugins on an aether_article_with_sets body', function () {
    $html = renderBardMutatorBody('aether_article_with_sets');

    // The list-item paragraph is stripped by the site plugin; a top-level one is kept
    expect($html)->toContain('<li>Item</li>')
        ->and($html)->toContain('<p>After</p>');
});

it('renders a stock bard body the same way', function () {
    // The control: the Bard Mutator's own hooks cover the stock fieldtype
    expect(renderBardMutatorBody('bard'))->toBe(renderBardMutatorBody('aether_article_with_sets'));
});

it('builds the listing preview of an aether_article_with_sets body through the same plugins', function () {
    // The index preview runs the `pre-process-index` hook, the second of the two the
    // provider registers on the subclass
    $doc = [[
        'type' => 'bulletList',
        'content' => [[
            'type' => 'listItem',
            'content' => [[
                'type' => 'paragraph',
                'content' => [['type' => 'text', 'text' => 'Item']],
            ]],
        ]],
    ], [
        'type' => 'paragraph',
        'content' => [['type' => 'text', 'text' => 'After']],
    ]];

    $fieldtype = mustBe(Bard::class, (new Field('body', ['type' => 'aether_article_with_sets']))->fieldtype(), 'the Bard fieldtype');

    expect($fieldtype->preProcessIndex($doc))->toBe('<ul><li>Item</li></ul><p>After</p>');
});
