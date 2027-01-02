<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Render coverage for the `clinical_resources` archive's text search, its provider,
 * type, location and area of expertise filters, sort selector, result count and
 * reset (UAMS-Web/uams-statamic#1583, UAMS-Web/aether-clinical#459):
 * resources/views/clinical_resources/_listing.antlers.html and the
 * `clinical_resources_archive_filter` scope it runs.
 *
 * Built in an isolated Stache so the `collection:clinical_resources` tag and the
 * scopes run against real entries. The query parameters reach the template through
 * the cascade `get` variable on a live request; here they are passed explicitly to
 * `Antlers::parse`.
 *
 * @command php artisan test --compact tests/Feature/Views/ClinicalResourcesArchiveFilterTest.php
 */
uses(StacheIsolatedTestCase::class);

beforeEach(function (): void {
    // The resources collection is dated, so the default newest-first sort has dates to order by.
    foreach ([
        'clinical_resources' => ['Clinical Resources', true],
        'clinical_locations' => ['Clinical Locations', false],
        'clinical_expertise' => ['Areas of Expertise', false],
        'people' => ['People', false],
    ] as $handle => [$title, $dated]) {
        $collection = CollectionFacade::make($handle);
        $collection->title($title);
        $collection->dated($dated);
        $collection->save();
    }

    // Resource blueprints carrying the two relation fields the facets read.
    foreach (['article', 'video'] as $handle) {
        $blueprint = Blueprint::make($handle);
        $blueprint->setNamespace('collections.clinical_resources');
        $blueprint->setContents([
            'tabs' => ['main' => ['sections' => [['fields' => [
                ['handle' => 'title', 'field' => ['type' => 'text']],
                ['handle' => 'clinical_locations', 'field' => ['type' => 'entries', 'collections' => ['clinical_locations']]],
                ['handle' => 'clinical_expertise', 'field' => ['type' => 'entries', 'collections' => ['clinical_expertise']]],
            ]]]]],
        ]);
        $blueprint->save();
    }
    $expertiseBlueprint = Blueprint::make('clinical_expertise');
    $expertiseBlueprint->setNamespace('collections.clinical_expertise');
    $expertiseBlueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
    ]]]]]]);
    $expertiseBlueprint->save();

    // A content-page blueprint, for pages nested under an area that are not areas themselves.
    $pageBlueprint = Blueprint::make('page');
    $pageBlueprint->setNamespace('collections.clinical_expertise');
    $pageBlueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
    ]]]]]]);
    $pageBlueprint->save();

    // Two locations and two areas of expertise for the facets.
    foreach ([
        ['clinical_locations', 'loc-main', 'medical-center', 'UAMS Medical Center', null],
        ['clinical_locations', 'loc-north', 'north-clinic', 'North Clinic', null],
        ['clinical_expertise', 'aoe-lungs', 'pulmonology', 'Pulmonology', 'clinical_expertise'],
        ['clinical_expertise', 'aoe-cardio', 'cardiology', 'Cardiology', 'clinical_expertise'],
    ] as [$collection, $id, $slug, $title, $blueprint]) {
        /** @var Statamic\Entries\Entry $entry */
        $entry = Entry::make();
        $entry->collection($collection);
        if (is_string($blueprint)) {
            $entry->blueprint($blueprint);
        }
        $entry->id($id);
        $entry->slug($slug);
        $entry->published(true);
        $entry->data(['title' => $title]);
        $entry->saveQuietly();
    }

    // Four resources across both types, dates and relations.
    foreach ([
        'r-asthma' => ['Asthma Basics', 'article', '2026-01-10', ['loc-main'], ['aoe-lungs']],
        'r-breathing' => ['Breathing Exercises', 'video', '2026-03-05', ['loc-main', 'loc-north'], ['aoe-lungs']],
        'r-cardiac' => ['Cardiac Rehab Guide', 'article', '2026-02-01', ['loc-north'], ['aoe-cardio']],
        'r-diet' => ['Diet After Surgery', 'article', '2025-12-01', [], []],
    ] as $id => [$title, $blueprint, $date, $locations, $areas]) {
        /** @var Statamic\Entries\Entry $entry */
        $entry = Entry::make();
        $entry->collection('clinical_resources');
        $entry->blueprint($blueprint);
        $entry->id($id);
        $entry->slug(substr($id, 2));
        $entry->date($date);
        $entry->published(true);
        $entry->data(array_filter([
            'title' => $title,
            'clinical_locations' => $locations,
            'clinical_expertise' => $areas,
        ], static fn (mixed $value): bool => $value !== []));
        $entry->saveQuietly();
    }

    // A provider relating two of them, for the provider filter.
    /** @var Statamic\Entries\Entry $person */
    $person = Entry::make();
    $person->collection('people');
    $person->id('mccoy');
    $person->slug('mccoy');
    $person->published(true);
    $person->data(['title' => 'Leonard McCoy', 'clinical_resources' => ['r-asthma', 'r-cardiac']]);
    $person->saveQuietly();
});

/**
 * Render the resources listing partial with the given `get` query params.
 *
 * @param  array<string, string|list<string>>  $get
 */
function renderResourcesArchive(array $get = []): string
{
    return (string) Antlers::parse(
        '{{ partial:clinical_resources/listing }}',
        ['get' => $get, 'url' => '/health/clinical-resource'],
        true
    );
}

/**
 * The resource titles in the order the listing renders them.
 *
 * @return list<string>
 */
function renderedResourceTitles(string $html): array
{
    preg_match_all('~<span class="name" itemprop="https://schema.org/name">([^<]*)</span>~', $html, $matches);

    return $matches[1];
}

/**
 * The text of the result count.
 */
function renderedResourceCount(string $html): string
{
    preg_match('~<span class="result-count resources-result-count">([^<]*)</span>~', $html, $matches);

    return trim($matches[1] ?? '');
}

/**
 * The chosen filters as the list shows them, each keyed by its text, with the
 * address that removes it.
 *
 * @return array<string, string>
 */
function renderedResourceSelections(string $html): array
{
    preg_match_all('~<span class="facetwp-selection-label">([^<]*)</span>([^<]*)<a href="([^"]*)"~', $html, $matches, PREG_SET_ORDER);

    $selections = [];
    foreach ($matches as [, $label, $text, $url]) {
        $selections[$label.' '.trim($text)] = $url;
    }

    return $selections;
}

it('lists every resource newest first with the full count and no selections', function (): void {
    $html = renderResourcesArchive();

    expect(renderedResourceTitles($html))->toBe(['Breathing Exercises', 'Cardiac Rehab Guide', 'Asthma Basics', 'Diet After Surgery'])
        ->and(renderedResourceCount($html))->toBe('4 Clinical Resources')
        ->and($html)->not->toContain('resources-selections')
        ->and($html)->toContain('<option value="newest" selected>');
});

it('reorders the list for each sort option', function (string $sort, array $titles): void {
    $html = renderResourcesArchive(['sort' => $sort]);

    expect(renderedResourceTitles($html))->toBe($titles)
        ->and($html)->toContain('<option value="'.$sort.'" selected>');
})->with([
    'oldest' => ['oldest', ['Diet After Surgery', 'Asthma Basics', 'Cardiac Rehab Guide', 'Breathing Exercises']],
    'title A to Z' => ['title_asc', ['Asthma Basics', 'Breathing Exercises', 'Cardiac Rehab Guide', 'Diet After Surgery']],
    'title Z to A' => ['title_desc', ['Diet After Surgery', 'Cardiac Rehab Guide', 'Breathing Exercises', 'Asthma Basics']],
]);

it('falls back to newest first for an unknown sort key', function (): void {
    $html = renderResourcesArchive(['sort' => 'title:asc']);

    expect(renderedResourceTitles($html))->toBe(['Breathing Exercises', 'Cardiac Rehab Guide', 'Asthma Basics', 'Diet After Surgery']);
});

it('searches titles case-insensitively and counts the matches', function (): void {
    $html = renderResourcesArchive(['q' => 'BREATH']);

    expect(renderedResourceTitles($html))->toBe(['Breathing Exercises'])
        ->and(renderedResourceCount($html))->toBe('1 Clinical Resource')
        ->and(array_keys(renderedResourceSelections($html)))->toBe(['Search: BREATH']);
});

it('narrows by location and names the selected location', function (): void {
    $html = renderResourcesArchive(['location' => 'north-clinic']);

    expect(renderedResourceTitles($html))->toBe(['Breathing Exercises', 'Cardiac Rehab Guide'])
        ->and(renderedResourceCount($html))->toBe('2 Clinical Resources')
        ->and(array_keys(renderedResourceSelections($html)))->toBe(['Location: North Clinic'])
        ->and($html)->toContain('<option value="north-clinic" selected>North Clinic</option>');
});

it('narrows by area of expertise and names the selected area', function (): void {
    $html = renderResourcesArchive(['expertise' => 'pulmonology']);

    expect(renderedResourceTitles($html))->toBe(['Breathing Exercises', 'Asthma Basics'])
        ->and(array_keys(renderedResourceSelections($html)))->toBe(['Area of Expertise: Pulmonology']);
});

it('combines search, facets, type and provider', function (): void {
    // Pulmonology at the medical center is asthma and breathing; the article type drops
    // the video, and the provider relates asthma.
    $html = renderResourcesArchive([
        'location' => 'medical-center',
        'expertise' => 'pulmonology',
        'type' => 'article',
        'provider' => 'mccoy',
        'q' => 'asthma',
    ]);

    expect(renderedResourceTitles($html))->toBe(['Asthma Basics'])
        ->and(renderedResourceCount($html))->toBe('1 Clinical Resource');

    // Dropping the type lets the video back in only when the provider does not exclude it.
    $withoutType = renderResourcesArchive(['location' => 'medical-center', 'expertise' => 'pulmonology']);
    expect(renderedResourceTitles($withoutType))->toBe(['Breathing Exercises', 'Asthma Basics']);
});

it('keeps every chosen filter in the form', function (): void {
    // One form holds them all, so changing one filter cannot drop another: a reader who
    // came from a provider's profile stays on that provider's resources.
    $html = renderResourcesArchive([
        'type' => 'article',
        'provider' => 'mccoy',
        'q' => 'heart & lung',
        'location' => 'north-clinic',
        'sort' => 'oldest',
    ]);

    expect($html)->toContain('action="/health/clinical-resource"')
        ->and($html)->toContain('name="type[]" value="article" checked>')
        ->and($html)->toContain('<option value="mccoy" selected>Leonard McCoy</option>')
        ->and($html)->toContain('value="heart &amp; lung"')
        ->and($html)->toContain('<option value="north-clinic" selected>North Clinic</option>')
        ->and($html)->toContain('name="sort" form="resources-filter"')
        ->and($html)->toContain('<option value="oldest" selected>');
});

it('removes one filter and keeps the others', function (): void {
    $selections = renderedResourceSelections(renderResourcesArchive([
        'type' => ['article', 'video'],
        'provider' => 'mccoy',
        'expertise' => 'cardiology',
        'sort' => 'oldest',
        'page' => '2',
    ]));

    // Each address drops its own filter, and starts again on the first page.
    expect($selections)->toBe([
        'Clinical Resource Type: Article' => '/health/clinical-resource?type%5B0%5D=video&amp;provider=mccoy&amp;expertise=cardiology&amp;sort=oldest',
        'Clinical Resource Type: Video' => '/health/clinical-resource?type%5B0%5D=article&amp;provider=mccoy&amp;expertise=cardiology&amp;sort=oldest',
        'Provider: Leonard McCoy' => '/health/clinical-resource?type%5B0%5D=article&amp;type%5B1%5D=video&amp;expertise=cardiology&amp;sort=oldest',
        'Area of Expertise: Cardiology' => '/health/clinical-resource?type%5B0%5D=article&amp;type%5B1%5D=video&amp;provider=mccoy&amp;sort=oldest',
    ]);
});

it('escapes a provider slug reflected from the query string', function (): void {
    $slug = '" onmouseover=alert(1) x="';
    $html = renderResourcesArchive(['provider' => $slug, 'q' => 'asthma']);

    // The slug names nobody, so it is no filter; it stays only in the address that removes the search.
    expect($html)->not->toContain('" onmouseover=alert(1)')
        ->and(renderedResourceSelections($html))->toBe([
            'Search: asthma' => '/health/clinical-resource?provider='.urlencode($slug),
        ]);
});

it('shows the filtered empty state with a reset link when nothing matches', function (): void {
    $html = renderResourcesArchive(['q' => 'zzz', 'location' => 'medical-center']);

    expect(renderedResourceTitles($html))->toBe([])
        ->and(renderedResourceCount($html))->toBe('0 Clinical Resources')
        ->and($html)->toContain('No clinical resources match these filters.')
        ->and($html)->toContain('<a href="/health/clinical-resource" class="resources-filter-reset">Show all clinical resources</a>');
});

it('matches nothing for a facet slug that names no entry', function (): void {
    $html = renderResourcesArchive(['location' => 'nowhere']);

    expect(renderedResourceTitles($html))->toBe([])
        ->and($html)->toContain('No clinical resources match these filters.');
});

it('resets to the full archive from the reset control', function (): void {
    $filtered = renderResourcesArchive(['q' => 'asthma', 'type' => 'article']);

    // Reset links to the archive root, and the root lists everything.
    expect($filtered)->toContain('<a href="/health/clinical-resource" class="btn btn-outline-primary resources-filter-reset">Reset</a>')
        ->and(renderedResourceTitles(renderResourcesArchive()))->toHaveCount(4);
});

it('escapes a search term reflected from the query string', function (): void {
    $html = renderResourcesArchive(['q' => '"><script>alert(1)</script>']);

    expect($html)->toContain('value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"')
        ->and($html)->not->toContain('<script>alert(1)')
        ->and($html)->not->toContain('value=""><script>');
});

it('offers only the published entries a listed resource relates to, in title order', function (): void {
    // Neither an unpublished location nor one no resource relates to is an option.
    foreach ([
        ['loc-closed', 'closed-site', 'Closed Site', false],
        ['loc-unused', 'east-clinic', 'East Clinic', true],
    ] as [$id, $slug, $title, $published]) {
        /** @var Statamic\Entries\Entry $entry */
        $entry = Entry::make();
        $entry->collection('clinical_locations');
        $entry->id($id);
        $entry->slug($slug);
        $entry->published($published);
        $entry->data(['title' => $title]);
        $entry->saveQuietly();
    }

    /** @var Statamic\Entries\Entry $resource */
    $resource = Entry::find('r-diet');
    $resource->set('clinical_locations', ['loc-closed']);
    $resource->saveQuietly();

    $html = renderResourcesArchive();
    preg_match_all('~<option value="([^"]*)"~', $html, $matches);

    expect($matches[1])->toBe(['', 'mccoy', '', 'north-clinic', 'medical-center', '', 'cardiology', 'pulmonology', 'newest', 'oldest', 'title_asc', 'title_desc']);
});
