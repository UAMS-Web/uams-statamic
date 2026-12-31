<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Renders the People Showcase item partial to lock the UAMS-Web/uams-statamic-archive#43 heading-link guard:
 * a person at the Listed visibility level (`visibility_level`) renders an
 * UNLINKED heading even when a `permalink` is present, while a person at Full is
 * linked. The guard in the partial mirrors
 * `UAMSWeb\Aether\People\Entries\PersonEntry::route()`, so suppression is consistent end to end.
 *
 * Template-only (Antlers partial); content-gated like the sibling
 * `PeopleShowcaseJobTitlePartialTest` — the partial and the `people` collection
 * live in the `content/` submodule, so these self-skip without it and run in CI.
 *
 * @command  php artisan test --compact tests/Feature/PeopleShowcaseProfileSuppressionPartialTest.php
 */

/**
 * Resolve the `people` collection, skipping when the submodule is absent.
 */
function profileSuppressionRequirePeopleCollection(): CollectionContract
{
    $collection = Collection::find('people');

    if (! $collection) {
        ContentSubmodule::reportMissing('people collection');
    }

    return $collection;
}

/**
 * Render the showcase item partial for a person with the given
 * `visibility_level` and an injected own-profile `permalink`.
 *
 * @param  string  $level  The person's public visibility level
 * @return string The rendered heading markup
 */
function profileSuppressionRenderItem(string $level): string
{
    $collection = profileSuppressionRequirePeopleCollection();

    $entry = Entry::make();
    Assert::assertInstanceOf(StatamicEntry::class, $entry);

    /** @var StatamicEntry $entry */
    $entry->collection($collection);
    $entry->blueprint('person');
    $entry->locale('default');
    $entry->data([
        'title' => 'Jane Doe',
        'visibility_level' => $level,
    ]);

    /** @var array<string, mixed> $context */
    $context = $entry->toAugmentedArray();

    // The block normally supplies these; the default switch arm links to the
    // person's own `permalink`, since the person may be on another site.
    $context['permalink'] = 'https://people.example.test/people/jane-doe';
    $context['display_detail'] = [['key' => 'name']];
    $context['block'] = [
        'entry_link_query' => true,
        'entry_link_url' => 'entry',
    ];

    return (string) Antlers::parse(
        '{{ partial:page_builder/uamsweb_block_people_item }}',
        $context,
        true
    );
}

it('does not link the heading at the Listed level', function () {
    $html = profileSuppressionRenderItem('listed');

    // The name renders as the heading text — `widont` joins the last two words
    // with a non-breaking space — and is NOT wrapped in a profile-page link.
    expect($html)->toContain('<h3 class="uamspeople-box-title">Jane&nbsp;Doe</h3>');
    expect($html)->not->toContain('href="https://people.example.test/people/jane-doe"');
});

it('links the heading to the profile page at the Full level', function () {
    $html = profileSuppressionRenderItem('full');

    // The same name renders linked to the person's own profile page.
    expect($html)->toContain('<h3 class="uamspeople-box-title"><a href="https://people.example.test/people/jane-doe">Jane&nbsp;Doe</a></h3>');
    expect($html)->toContain('href="https://people.example.test/people/jane-doe"');
});
