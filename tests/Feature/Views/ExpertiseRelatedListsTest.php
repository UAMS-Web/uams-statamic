<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\Taxonomy;
use Statamic\Fields\Field;
use Tests\Support\StacheIsolatedTestCase;

/**
 * The related-entity sections on an Area of Expertise page (UAMS-Web/uams-statamic#1601), which
 * `clinical_expertise/_related` renders in the markup of the WordPress page
 * (UAMS-Web/aether-clinical#543).
 *
 * Each relation is a real augmented `entries` value over entries in an isolated Stache, so an
 * empty or all-unpublished relation reaches the view as the query builder it is in production,
 * which a bare `{{ if }}` reads as truthy.
 *
 * @command  php artisan test --compact tests/Feature/Views/ExpertiseRelatedListsTest.php
 */
uses(StacheIsolatedTestCase::class);

const EXPERTISE_RELATED_TARGETS = 'related_targets';

beforeEach(function (): void {
    $collection = CollectionFacade::make(EXPERTISE_RELATED_TARGETS);
    $collection->title('Related Targets');
    $collection->routes('/targets/{slug}');
    $collection->save();

    // The location filter lists the regions (UAMS-Web/aether-clinical#538)
    $regions = mustBe(Statamic\Taxonomies\Taxonomy::class, Taxonomy::make('regions'), 'the regions taxonomy');
    $regions->title('Regions');
    $regions->save();
});

/**
 * Persist one related entry.
 */
function expertiseRelatedEntry(string $id, string $title, bool $published = true): void
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection(EXPERTISE_RELATED_TARGETS);
    $entry->id($id);
    $entry->slug($id);
    $entry->published($published);
    $entry->data(['title' => $title]);
    $entry->saveQuietly();
}

/**
 * A real augmented `entries` relation over the given ids.
 *
 * @param  list<string>  $ids  The ids the relation stores.
 */
function expertiseRelation(array $ids): mixed
{
    $field = Blueprint::makeFromFields([
        'related' => ['type' => 'entries', 'collections' => [EXPERTISE_RELATED_TARGETS]],
    ])->field('related');
    if (! $field instanceof Field) {
        throw new RuntimeException('The fixture blueprint did not yield a `related` field.');
    }

    $field->setValue($ids);
    $augmented = $field->augment();
    if (! $augmented instanceof Field) {
        throw new RuntimeException('The fixture `related` field did not augment.');
    }

    return $augmented->value();
}

/**
 * Render the expertise related blocks with the given relations, every other one empty.
 *
 * @param  array<string, list<string>>  $relations  Stored ids, keyed by relation handle.
 */
function renderExpertiseRelated(array $relations): string
{
    $scope = ['title' => 'Cardiology', 'url' => '/cardiology'];
    foreach (['clinical_locations', 'clinical_conditions', 'clinical_services'] as $handle) {
        $scope[$handle] = expertiseRelation($relations[$handle] ?? []);
    }

    return (string) Antlers::parse('{{ partial:clinical_expertise/related }}', $scope, true);
}

it('renders no section for an empty or all-unpublished relation', function (string $handle, string $section, array $ids): void {
    expertiseRelatedEntry('draft', 'Draft Entry', published: false);
    expertiseRelatedEntry('shown', 'Shown Entry');

    // Another list is populated, so the page has a section and only the gate under test decides.
    $other = $handle === 'clinical_conditions' ? 'clinical_services' : 'clinical_conditions';
    $html = renderExpertiseRelated([$handle => $ids, $other => ['shown']]);

    expect($html)->not->toContain($section)
        ->and($html)->not->toContain('Draft Entry')
        ->and($html)->toContain('Shown Entry');
})->with([
    'locations, empty' => ['clinical_locations', 'id="locations"', []],
    'locations, unpublished' => ['clinical_locations', 'id="locations"', ['draft']],
    'conditions, empty' => ['clinical_conditions', 'id="conditions"', []],
    'conditions, unpublished' => ['clinical_conditions', 'id="conditions"', ['draft']],
    'treatments, empty' => ['clinical_services', 'id="treatments"', []],
    'treatments, unpublished' => ['clinical_services', 'id="treatments"', ['draft']],
]);

it('renders nothing when every relation is empty', function (): void {
    expertiseRelatedEntry('draft', 'Draft Entry', published: false);

    $html = renderExpertiseRelated(['clinical_locations' => ['draft']]);

    expect(trim($html))->toBe('');
});

it('renders each populated section with its id, heading and entries', function (): void {
    expertiseRelatedEntry('clinic', 'Heart Clinic');
    expertiseRelatedEntry('afib', 'Atrial Fibrillation');
    expertiseRelatedEntry('ablation', 'Cardiac Ablation');

    $html = renderExpertiseRelated([
        'clinical_locations' => ['clinic'],
        'clinical_conditions' => ['afib'],
        'clinical_services' => ['ablation'],
    ]);

    expect($html)->toContain('<section class="uams-module location-list bg-auto" id="locations"')
        ->and($html)->toContain('data-jump-link="Locations"><span class="title">Locations</span></h2>')
        ->and($html)->toContain('id="conditions"')
        ->and($html)->toContain('data-jump-link="Conditions"')
        ->and($html)->toContain('id="treatments"')
        ->and($html)->toContain('>Heart Clinic</a>')
        ->and($html)->toContain('href="/targets/clinic"')
        ->and($html)->toContain('Atrial Fibrillation')
        ->and($html)->toContain('Cardiac Ablation');
});

it('escapes a title carrying markup in the expertise lists', function (string $handle): void {
    expertiseRelatedEntry('marked', '<img src=x onerror=alert(1)> Heart & "Lung"');

    $html = renderExpertiseRelated([$handle => ['marked']]);

    expect($html)->not->toContain('<img src=x')
        ->and($html)->toContain('&lt;img src=x onerror=alert(1)&gt; Heart &amp; &quot;Lung&quot;');
})->with(['clinical_locations', 'clinical_conditions', 'clinical_services']);
