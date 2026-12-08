<?php

declare(strict_types=1);

use Statamic\Facades\Fieldset;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldset as FieldsetInstance;
use Statamic\Fields\Fieldtype;
use Tests\TestCase;

uses(TestCase::class);

/*
 * UAMS-Web/uams-statamic#1718: the common Bard field's `reusable_content` set imports its
 * fields from `aether-reusable-content`, which owns the set. `aether-page-builder` stops
 * shipping it from v0.2.0, so an import still pointed there would stop resolving when the
 * page builder moves past v0.1.1 (UAMS-Web/uams-statamic#1585).
 *
 * The common Bard field is `aether-page-builder::article_with_sets` since
 * UAMS-Web/uams-statamic#1703, and its fieldtype takes its sets from the page builder's
 * registry rather than from the YAML, so the first test reads the sets the fieldtype
 * serves.
 *
 * The first test reads the import from the real field; the second resolves the
 * namespaced set through Statamic on the current lock, so a namespace that does not
 * resolve fails here rather than on the first page that renders the set.
 *
 * @command php artisan test --compact tests/Feature/Fieldsets/ReusableContentBasicPageImportTest.php
 */

/**
 * The `reusable_content` set's field list, as the page builder's `article_with_sets` field serves it.
 *
 * @return list<array<string, mixed>>
 */
function reusableContentSetFields(): array
{
    $fieldset = mustBe(FieldsetInstance::class, Fieldset::find('aether-page-builder::article_with_sets'), 'the aether-page-builder::article_with_sets fieldset');

    // The Bard field that carries the page article and its sets
    $field = mustBe(Field::class, $fieldset->fields()->get('article_with_sets'), 'the article_with_sets field');

    /** @var array{sets?: array{reusable_content?: array{sets?: array{reusable_content?: array{fields?: list<array<string, mixed>>}}}}} $config */
    $config = mustBe(Fieldtype::class, $field->fieldtype(), 'the article_with_sets fieldtype')->config();

    return $config['sets']['reusable_content']['sets']['reusable_content']['fields'] ?? [];
}

it('imports the reusable-content basic-page set from aether-reusable-content', function (): void {
    expect(reusableContentSetFields())
        ->toBe([['import' => 'aether-reusable-content::uamsweb_set_reusable_content_basic_page']]);
});

it('resolves the imported set to its single-entry reference field', function (): void {
    $fieldset = mustBe(
        FieldsetInstance::class,
        Fieldset::find('aether-reusable-content::uamsweb_set_reusable_content_basic_page'),
        'the reusable-content basic-page set',
    );

    // The set's one field, as the add-on ships it on the current lock
    $content = mustBe(Field::class, $fieldset->fields()->get('content'), 'the content field');

    expect($content->type())->toBe('entries')
        ->and($content->get('collections'))->toBe(['reusable_content'])
        ->and($content->get('max_items'))->toBe(1);
});
