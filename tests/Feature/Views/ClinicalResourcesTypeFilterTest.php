<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Integration coverage for the clinical_resources index resource-type filter
 * (UAMS-Web/uams-statamic-archive#1468): the "Type" checkboxes of the list's filter form drive the
 * listing's `?type=` or `?type[]=` query, which narrows the list to the chosen
 * blueprint subtypes through the `clinical_resources_archive_filter` scope; an
 * empty or absent type lists every subtype.
 *
 * Built in an isolated Stache with per-subtype blueprints so the
 * `collection:clinical_resources` tag and the scope run against real,
 * differently-blueprinted entries. `get:type` reaches the template through the
 * cascade `get` variable, passed explicitly to `Antlers::parse` here.
 *
 * @command php artisan test --compact tests/Feature/Views/ClinicalResourcesTypeFilterTest.php
 */
uses(StacheIsolatedTestCase::class);

beforeEach(function (): void {
    // Dated, mirroring the real collection — the listing sorts `date:desc`.
    $collection = CollectionFacade::make('clinical_resources');
    $collection->title('Clinical Resources');
    $collection->dated(true);
    $collection->save();

    // The list reads which spotlight providers have a public profile from this collection
    $people = CollectionFacade::make('people');
    $people->title('People');
    $people->save();

    // Per-subtype blueprints so the `article` and `video` types resolve on the
    // entry's blueprint handle (a bare collection gives every entry the default
    // handle, so the type filter could not tell them apart).
    foreach (['article', 'video'] as $handle) {
        $blueprint = Blueprint::make($handle);
        $blueprint->setNamespace('collections.clinical_resources');
        $blueprint->setContents([
            'tabs' => ['main' => ['sections' => [['fields' => [
                ['handle' => 'title', 'field' => ['type' => 'text']],
                ['handle' => 'intro', 'field' => ['type' => 'textarea']],
            ]]]]],
        ]);
        $blueprint->save();
    }

    /** @var Statamic\Entries\Entry $article */
    $article = Entry::make();
    $article->collection('clinical_resources');
    $article->blueprint('article');
    $article->slug('managing-diabetes');
    $article->date('2026-01-02');
    $article->published(true);
    $article->data(['title' => 'Managing Diabetes', 'intro' => 'A written guide.']);
    $article->saveQuietly();

    /** @var Statamic\Entries\Entry $video */
    $video = Entry::make();
    $video->collection('clinical_resources');
    $video->blueprint('video');
    $video->slug('surgery-overview');
    $video->date('2026-01-01');
    $video->published(true);
    $video->data(['title' => 'Surgery Overview', 'intro' => 'A short film.']);
    $video->saveQuietly();
});

/**
 * Render the resources listing partial with the given `get` query params.
 *
 * @param  array<string, string|list<string>>  $get
 */
function renderResourcesTypeFilterListing(array $get = []): string
{
    return (string) Antlers::parse('{{ partial:clinical_resources/listing }}', ['get' => $get], true);
}

it('lists every subtype when no type filter is active', function (): void {
    $out = renderResourcesTypeFilterListing();

    expect($out)->toContain('Managing Diabetes')->toContain('Surgery Overview');
});

it('narrows the listing to only entries of the selected subtype', function (): void {
    $out = renderResourcesTypeFilterListing(['type' => 'article']);

    expect($out)->toContain('Managing Diabetes');
    expect($out)->not->toContain('Surgery Overview');
});

it('lists the entries of every chosen subtype', function (): void {
    $out = renderResourcesTypeFilterListing(['type' => ['article', 'video']]);

    expect($out)->toContain('Managing Diabetes')->toContain('Surgery Overview');
});

it('offers each subtype the list has as a checkbox with its number', function (): void {
    $out = renderResourcesTypeFilterListing();

    expect($out)
        ->toContain('name="type[]" value="article">')
        ->toContain('<label class="form-check-label" for="resources-type-article">Article (1)</label>')
        ->toContain('name="type[]" value="video">')
        ->toContain('<label class="form-check-label" for="resources-type-video">Video (1)</label>')
        // No resource is a document, so the type is not offered.
        ->not->toContain('value="document"');
});

it('checks only the chosen subtype and still counts the others', function (): void {
    $out = renderResourcesTypeFilterListing(['type' => 'article']);

    expect($out)
        ->toContain('name="type[]" value="article" checked>')
        ->toContain('Video (1)</label>')
        ->and(substr_count($out, ' checked>'))->toBe(1);
});
