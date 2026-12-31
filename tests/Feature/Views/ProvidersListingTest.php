<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use Tests\Support\ClinicalProviderFixtures;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Coverage for the UAMS-Web/uams-statamic-archive#1070 clinical-provider directory listing rendered at the
 * `people` mount (`/provider`). `people/provider/index` serves at the mount and delegates
 * to the `people/provider/_listing` partial, which lists the eligible, searchable provider
 * subset via UAMS-Web/uams-statamic-archive#919's computed-tag conditions
 * (`clinical_provider_profile_eligible_query:is="true" searchable:is="true"`) — the
 * same pair the Find-a-Doc Providers block uses.
 *
 * Real `people` entries are built in an isolated Stache so the collection tag filters
 * against real entries, exactly as at the live mount URL.
 *
 * @command php artisan test --compact tests/Feature/Views/ProvidersListingTest.php
 */
uses(StacheIsolatedTestCase::class);

afterEach(function (): void {
    // Reset the current site so a case that switches to `health` (the mount site)
    // cannot leak that context into a later test in this process.
    Site::setCurrent('default');
});

beforeEach(function (): void {
    $peopleCollection = CollectionFacade::make('people');
    $peopleCollection->title('People');
    // The live directory mounts on the `health` site (`/health/provider`) while the
    // `people` collection lists only `default` (#2211), so the cases that render on
    // `health` read across sites, as the mount does (UAMS-Web/uams-statamic-archive#1635).
    $peopleCollection->sites(['default']);
    $peopleCollection->save();

    // The filter form loops these collections and taxonomies for its options (UAMS-Web/uams-statamic-archive#570);
    // they must exist (entries optional: an empty collection just renders the
    // "Any …" default) or the partial errors.
    foreach (['clinical_expertise', 'clinical_conditions', 'clinical_services', 'clinical_locations', 'patient_types'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->title($handle);
        $collection->save();
    }

    foreach (['regions'] as $handle) {
        /** @var Statamic\Taxonomies\Taxonomy $taxonomy */
        $taxonomy = Taxonomy::make($handle);
        $taxonomy->title($handle);
        $taxonomy->save();
    }
    // Every eligible provider links a published location since UAMS-Web/uams-statamic-archive#3123, and the row
    // lists those locations. Without an `entries` field declaring them the IDs stay
    // raw strings the row cannot read; the real person.yaml declares the field.
    $blueprint = Blueprint::make('person');
    $blueprint->setNamespace('collections.people');
    $blueprint->setContents([
        'tabs' => ['main' => ['sections' => [['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ['handle' => 'clinical_locations', 'field' => ['type' => 'entries', 'collections' => ['clinical_locations']]],
        ]]]]],
    ]);
    $blueprint->save();
});

/**
 * The minimum people field set where every clinical-provider eligibility base rule
 * passes (mirrors config/clinical_provider_profile.php `base`).
 *
 * @return array<string, mixed>
 */
function s1070EligibleBaseFields(): array
{
    return [
        'uams_worker_query' => true,
        'uams_worker_subtype' => 'employee',
        'uams_employee_subtype' => 'regular',
        'trainee_type' => 'none',
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'clinical_locations' => [ClinicalProviderFixtures::publishedLocationId()],
    ];
}

/**
 * Persist an eligible-by-default people entry; overrides make it ineligible or
 * not searchable.
 *
 * @param  array<string, mixed>  $fields
 */
function makeS1070Person(string $slug, string $title, array $fields = []): EntryInstance
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->collection('people');
    $entry->slug($slug);
    $entry->published(true);
    $entry->data([
        ...s1070EligibleBaseFields(),
        'title' => $title,
        'credentials' => ['md'],
        ...$fields,
    ]);
    $entry->saveQuietly();

    return $entry;
}

/**
 * Persist a published entry a provider can relate to, and return its id.
 *
 * @param  array<string, mixed>  $data
 */
function makeS1070Related(string $collection, string $slug, array $data): string
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->collection($collection);
    $entry->id($slug.'-id');
    $entry->slug($slug);
    $entry->published(true);
    $entry->data($data);
    $entry->saveQuietly();

    return $slug.'-id';
}

/**
 * Render the provider list with the given query string.
 *
 * @param  array<string, string|list<string>>  $get
 */
function renderS1070Listing(array $get = []): string
{
    return (string) Antlers::parse('{{ partial:people/provider/listing }}', ['get' => $get, 'url' => '/health/provider'], true);
}

/**
 * The provider names in the order the list renders its rows.
 *
 * @return list<string>
 */
function renderedS1070Names(string $html): array
{
    preg_match_all('~<span class="name">([^<]*)</span>~', $html, $matches);

    return $matches[1];
}

/**
 * The text of the result count.
 */
function renderedS1070Count(string $html): string
{
    preg_match('~<span class="result-count providers-result-count">([^<]*)</span>~', $html, $matches);

    return trim($matches[1] ?? '');
}

it('lists only eligible, searchable providers via the collection conditions', function (): void {
    $mccoy = makeS1070Person('leonard-mccoy', 'Leonard McCoy');
    makeS1070Person('pavel-chekov', 'Pavel Chekov', ['trainee_type' => 'resident']);
    makeS1070Person('hikaru-sulu', 'Hikaru Sulu', [
        'clinical_separated_query' => true,
        'separated_start_date' => Carbon::yesterday()->toDateString(),
        'separated_end_date' => Carbon::tomorrow()->toDateString(),
    ]);
    makeS1070Person('nyota-uhura', 'Nyota Uhura', ['hidden_from_provider_list_query' => true]);

    // The exact condition pair people/provider/_listing uses.
    $out = (string) Antlers::parse(
        '{{ collection:people clinical_provider_profile_eligible_query:is="true" searchable:is="true" sort="title" }}[{{ title }}]{{ /collection:people }}',
        [],
        true,
    );

    expect($out)->toContain('[Leonard McCoy]');      // eligible + searchable
    expect($out)->not->toContain('[Pavel Chekov]');  // resident → ineligible
    expect($out)->not->toContain('[Hikaru Sulu]');   // actively separated → not searchable
    expect($out)->not->toContain('[Nyota Uhura]');   // hidden → not searchable

    expect($mccoy->id())->not->toBeNull();
});

it('renders one row per eligible provider in the listing partial', function (): void {
    makeS1070Person('leonard-mccoy', 'Leonard McCoy');
    makeS1070Person('pavel-chekov', 'Pavel Chekov', ['trainee_type' => 'resident']);

    $out = renderS1070Listing();

    // The ineligible resident is filtered out, and the empty state is absent.
    expect(renderedS1070Names($out))->toBe(['Leonard McCoy'])
        ->and(substr_count($out, '>Full Profile</a>'))->toBe(1)
        ->and($out)->not->toContain('No clinical providers are available.');
});

it('shows the empty state when no provider is eligible', function (): void {
    makeS1070Person('pavel-chekov', 'Pavel Chekov', ['trainee_type' => 'resident']);

    $out = renderS1070Listing();

    // An empty list with nothing chosen is not a filter that matched nobody.
    expect($out)->toContain('No clinical providers are available.')
        ->and($out)->not->toContain('No providers match these filters.')
        ->and(renderedS1070Count($out))->toBe('0 Providers')
        ->and(renderedS1070Names($out))->toBe([]);
});

it('loads the Find-a-Doc SCSS for the people/provider/index provider directory', function (): void {
    // The directory's filter column and provider rows are styled by the Find-a-Doc
    // rules, which live in `uamswp_find_a_doc/app.scss`. `layout.antlers.html`
    // gates that bundle on the template being a Find-a-Doc/People template. UAMS-Web/uams-statamic-archive#568
    // dropped `people/index` from the gate when the old stub was inert; UAMS-Web/uams-statamic-archive#1070 revives
    // it as a real provider-listing template, re-homed to `people/provider/index` by
    // UAMS-Web/uams-statamic-archive#571 — so it must be back in the gate or the directory renders unstyled.
    $layout = File::get(resource_path('views/layout.antlers.html'));
    $fadScssGate = Str::of($layout)
        ->after('UAMSWP Find-a-Doc and People SCSS')
        ->before('uamswp_find_a_doc/app.scss')
        ->toString();

    expect($fadScssGate)
        ->toContain("'people/provider/index'")
        ->toContain("'people/show'");
});

it('filters through a GET form with a control for every filter (#570)', function (): void {
    /** @var Statamic\Taxonomies\Term $region */
    $region = Term::make('central-arkansas');
    $region->taxonomy('regions');
    /** @var LocalizedTerm $localizedRegion */
    $localizedRegion = $region->inDefaultLocale();
    $localizedRegion->data(['title' => 'Central Arkansas']);
    $region->saveQuietly();
    makeS1070Person('leonard-mccoy', 'Leonard McCoy', [
        'patient_types' => [makeS1070Related('patient_types', 'adults', ['title' => 'Adults'])],
        'language' => ['en'],
    ]);

    $out = renderS1070Listing();
    preg_match_all('~<(?:input|select)[^>]* name="([^"]*)"~', $out, $matches);

    // The server filters, so every control must be named and sit in the form that submits.
    // Specialty and ratings are deliberately absent.
    expect($out)->toContain('<form method="get" action="/health/provider" id="providers-filter"')
        ->and(array_values(array_unique($matches[1])))->toBe([
            'q', 'alpha', 'primary_care', 'accepting_patients', 'expertise', 'conditions', 'treatments',
            'patient_types[]', 'gender[]', 'language[]', 'location', 'region[]', 'sort',
        ])
        ->and($out)->toContain('name="sort" form="providers-filter"')
        ->and($out)->toContain('<a href="/health/provider" class="btn btn-outline-primary providers-filter-reset">Reset</a>');
});

it('narrows the list to the providers who match a filter (#570)', function (array $get, string $selection): void {
    /** @var array<string, string|list<string>> $get */
    makeS1070Person('leonard-mccoy', 'Leonard McCoy', [
        'gender' => 'Female',
        'language' => ['en'],
        'primary_care_query' => true,
        'person_name' => ['last_name' => ['text' => 'McCoy'], 'first_name' => ['text' => 'Leonard']],
        'expertise' => [makeS1070Related('clinical_expertise', 'cardiology', ['title' => 'Cardiology'])],
        'conditions' => [makeS1070Related('clinical_conditions', 'asthma', ['title' => 'Asthma'])],
        'treatments' => [makeS1070Related('clinical_services', 'bronchoscopy', ['title' => 'Bronchoscopy'])],
        'patient_types' => [makeS1070Related('patient_types', 'adults', ['title' => 'Adults'])],
        'clinical_locations' => [
            ClinicalProviderFixtures::publishedLocationId(),
            makeS1070Related('clinical_locations', 'main-campus', ['title' => 'Main Campus']),
        ],
    ]);
    makeS1070Person('hikaru-sulu', 'Hikaru Sulu', [
        'gender' => 'Male',
        'language' => ['ja'],
        'person_name' => ['last_name' => ['text' => 'Sulu'], 'first_name' => ['text' => 'Hikaru']],
    ]);

    $out = renderS1070Listing($get);

    expect(renderedS1070Names(renderS1070Listing()))->toBe(['Leonard McCoy', 'Hikaru Sulu'])
        ->and(renderedS1070Names($out))->toBe(['Leonard McCoy'])
        ->and(renderedS1070Count($out))->toBe('1 Provider')
        ->and($out)->toContain('aria-label="Remove '.$selection.'"');
})->with([
    'a name' => [['q' => 'MCCOY'], 'Search: MCCOY'],
    'a last name initial' => [['alpha' => 'M'], 'Last name starts with: M'],
    'primary care' => [['primary_care' => 'yes'], 'Primary care: Yes'],
    'gender' => [['gender' => ['female']], 'Gender: Female'],
    'language' => [['language' => ['en']], 'Language: English'],
    'an area of expertise' => [['expertise' => 'cardiology'], 'Area of Expertise: Cardiology'],
    'a condition' => [['conditions' => 'asthma'], 'Condition: Asthma'],
    'a treatment' => [['treatments' => 'bronchoscopy'], 'Treatment or Procedure: Bronchoscopy'],
    'a patient type' => [['patient_types' => ['adults']], 'Patient type: Adults'],
    'a location' => [['location' => 'main-campus'], 'Location: Main Campus'],
]);

it('says when no provider matches the filters and links back to the whole list (#570)', function (): void {
    makeS1070Person('leonard-mccoy', 'Leonard McCoy');

    $out = renderS1070Listing(['q' => 'spock']);

    expect($out)->toContain('No providers match these filters. <a href="/health/provider" class="providers-filter-reset">Show all providers</a>')
        ->and(renderedS1070Count($out))->toBe('0 Providers')
        ->and(renderedS1070Names($out))->toBe([]);
});

it('lists ten providers to a page (#570)', function (): void {
    foreach (range('a', 'k') as $letter) {
        makeS1070Person('crew-'.$letter, 'Crew '.$letter);
    }

    $out = renderS1070Listing();

    expect(renderedS1070Names($out))->toHaveCount(10)
        ->and(renderedS1070Count($out))->toBe('1-10 of 11 Providers')
        ->and($out)->toContain('Page 1 of 2')
        ->and($out)->toMatch('~href="[^"]*page[=/]2" rel="next"~');
});

it('escapes a provider name and a search term (no markup breakout)', function (): void {
    // Antlers is raw by default, and both reach text and attributes.
    makeS1070Person('evil', '"><img src=x onerror=alert(1)>Evil');

    $out = renderS1070Listing(['q' => '"><img']);

    expect($out)->not->toContain('"><img src=x')
        ->and($out)->toContain('value="&quot;&gt;&lt;img"')
        ->and(substr_count($out, '>Full Profile</a>'))->toBe(1);
});

it('surfaces the default-site providers when the directory renders on the health mount site (#1635)', function (): void {
    // The mount page lives on the `health` site (`/health/provider`), so at the live
    // URL `Site::current()` is `health`. The `people` entries live ONLY on `default`.
    // Statamic's `{{ collection }}` tag defaults `site` to the current site when the
    // install is multi-site (Tags/Collection/Entries: `where('site', current)`), so an
    // unqualified `{{ collection:people }}` renders EMPTY on the health mount — the
    // pre-existing bug this pins. The listing must query the canonical `default` site
    // explicitly so the directory surfaces providers on the mount, not just when a
    // test happens to render in the default-site context (the prior false-green).
    makeS1070Person('leonard-mccoy', 'Leonard McCoy');
    makeS1070Person('pavel-chekov', 'Pavel Chekov', ['trainee_type' => 'resident']);

    Site::setCurrent('health');

    $out = renderS1070Listing();

    expect(renderedS1070Names($out))->toBe(['Leonard McCoy'])
        ->and($out)->not->toContain('No clinical providers are available.');
});

it('points each provider row at the clinical lens URL, not the base people permalink (#571)', function (): void {
    // The row's links must lead to `/health/provider/{slug}`, the clinical lens, rather
    // than the provider's own `/people/{slug}` permalink. The URL comes from the lens
    // registry via `{{ people_lens_url }}`, so the route stays defined in one place.
    makeS1070Person('leonard-mccoy', 'Leonard McCoy');

    Site::setCurrent('health');

    $out = renderS1070Listing();

    expect($out)->toContain('href="/health/provider/leonard-mccoy"')
        ->and($out)->not->toContain('href="/people/leonard-mccoy"');
});

it('falls the row back to the entry permalink where the clinical lens is not active', function (): void {
    // On the canonical site the clinical lens has no route, so the tag yields nothing
    // and the row must degrade to the person's own URL rather than emit a dead link.
    makeS1070Person('leonard-mccoy', 'Leonard McCoy');

    Site::setCurrent('default');

    $out = renderS1070Listing();

    // The row still renders its button; it just carries the entry's own permalink
    // (empty in this isolated Stache, which configures no route) instead of a lens
    // URL that would 404 on this site.
    expect($out)->not->toContain('/health/provider/leonard-mccoy')
        ->and($out)->not->toContain('/provider/leonard-mccoy')
        ->and(substr_count($out, '>Full Profile</a>'))->toBe(1);
});

it('drops a provider from the eligible listing when their only location is unpublished (#3123)', function (): void {
    makeS1070Person('leonard-mccoy', 'Leonard McCoy');

    $template = '{{ collection:people clinical_provider_profile_eligible_query:is="true" }}[{{ title }}]{{ /collection:people }}';

    expect((string) Antlers::parse($template, [], true))->toContain('[Leonard McCoy]');

    /** @var EntryInstance $location */
    $location = Entry::find(ClinicalProviderFixtures::publishedLocationId());
    $location->published(false);
    $location->save();

    expect((string) Antlers::parse($template, [], true))->not->toContain('[Leonard McCoy]');
});

it('drops a provider from the eligible listing when their only location is deleted (#3123)', function (): void {
    makeS1070Person('leonard-mccoy', 'Leonard McCoy');

    $template = '{{ collection:people clinical_provider_profile_eligible_query:is="true" }}[{{ title }}]{{ /collection:people }}';

    expect((string) Antlers::parse($template, [], true))->toContain('[Leonard McCoy]');

    /** @var EntryInstance $location */
    $location = Entry::find(ClinicalProviderFixtures::publishedLocationId());
    $location->delete();

    expect((string) Antlers::parse($template, [], true))->not->toContain('[Leonard McCoy]');
});

it('adds a provider to the eligible listing when their only location is published (#3123)', function (): void {
    /** @var EntryInstance $location */
    $location = Entry::find(ClinicalProviderFixtures::publishedLocationId());
    $location->published(false);
    $location->save();

    makeS1070Person('leonard-mccoy', 'Leonard McCoy');

    $template = '{{ collection:people clinical_provider_profile_eligible_query:is="true" }}[{{ title }}]{{ /collection:people }}';

    expect((string) Antlers::parse($template, [], true))->not->toContain('[Leonard McCoy]');

    $location->published(true);
    $location->save();

    expect((string) Antlers::parse($template, [], true))->toContain('[Leonard McCoy]');
});

it('adds the first alternate name to an area of expertise in the directory filter (#72)', function (array $names, string $label): void {
    /** @var list<string> $names */
    // An area no listed provider has is not offered, so the provider must have it.
    makeS1070Person('leonard-mccoy', 'Leonard McCoy', ['expertise' => [makeS1070Related('clinical_expertise', 'digestive-health', [
        'title' => 'Digestive Health',
        'alternate_name' => array_map(fn (string $name): array => ['type' => 'new_set', 'enabled' => true, 'text' => $name], $names),
    ])]]);

    $out = renderS1070Listing();

    expect($out)->toContain('<option value="digestive-health">'.$label.'</option>');
})->with([
    'two alternate names' => [['Gastroenterology', 'GI'], 'Digestive Health (Gastroenterology)'],
    'no alternate name' => [[], 'Digestive Health'],
]);

it('counts and lists only the providers who accept new patients (#81)', function (): void {
    makeS1070Person('leonard-mccoy', 'Leonard McCoy', ['accepting_patients_query' => true]);
    makeS1070Person('christine-chapel', 'Christine Chapel', ['accepting_patients_query' => false]);
    // No answer stored at all
    makeS1070Person('nyota-uhura', 'Nyota Uhura');

    $out = renderS1070Listing();

    expect(renderedS1070Names($out))->toHaveCount(3)
        ->and($out)->toContain('name="accepting_patients" value="yes">')
        ->and($out)->toContain('Accepting new patients (1)</label>')
        ->and(renderedS1070Names(renderS1070Listing(['accepting_patients' => 'yes'])))->toBe(['Leonard McCoy']);
});
