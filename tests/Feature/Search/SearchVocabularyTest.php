<?php

declare(strict_types=1);

use App\Search\Loupe\SiteFilteredLoupeIndex;
use App\Search\PreparedQuery;
use App\Search\SearchVocabulary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Search;
use Statamic\Facades\Site;
use Statamic\Globals\GlobalSet as StatamicGlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Search\Http\Controllers\SuggestionsController;

uses(StacheIsolatedTestCase::class);

covers(SearchVocabulary::class, PreparedQuery::class, SiteFilteredLoupeIndex::class);

/**
 * The synonym groups and stop words the site search applies to what a reader types (#414).
 *
 * The first tests read what {@see SearchVocabulary::prepare()} makes of a phrase. The rest search
 * real Loupe indexes built from this test's own entries, with nothing stubbed.
 *
 * @command  php artisan test --compact tests/Feature/Search/SearchVocabularyTest.php
 */

/**
 * Save the global set that holds the lists.
 *
 * @param  mixed  $synonyms  The stored `synonyms` value: a list of rows, each with its `terms`.
 * @param  mixed  $stopWords  The stored `stop_words` value.
 */
function saveSearchVocabulary(mixed $synonyms, mixed $stopWords): void
{
    $set = mustBe(StatamicGlobalSet::class, GlobalSet::make(SearchVocabulary::GLOBAL_HANDLE), 'the search vocabulary set');
    $set->title('Search Vocabulary');
    $set->sites(['default' => null]);
    $set->save();

    $variables = mustBe(Variables::class, $set->makeLocalization('default'), 'the search vocabulary values');
    $variables->data(['synonyms' => $synonyms, 'stop_words' => $stopWords]);
    $variables->save();
}

/**
 * Save the lists most tests here use.
 */
function saveUsualSearchVocabulary(): void
{
    saveSearchVocabulary(
        [
            ['id' => 'heart', 'terms' => ['Cardiology', 'heart doctor', 'heart care']],
            ['id' => 'kidney', 'terms' => ['nephrology', 'kidney', 'renal']],
            ['id' => 'ent', 'terms' => ['otolaryngology', 'ENT', 'ear, nose and throat']],
        ],
        ['a', 'and', 'for', 'me', 'near', 'the', 'who']
    );
}

/**
 * Save a published `people` entry, without touching any search index.
 */
function searchVocabularyEntry(string $slug, string $title, string $content = ''): StatamicEntry
{
    /** @var StatamicEntry $entry */
    $entry = Entry::make();
    $entry->collection('people');
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published(true);
    $entry->data(['title' => $title, 'content' => $content]);
    $entry->saveQuietly();

    return $entry;
}

/**
 * The titles a search returns, best first, from an index built from this test's entries.
 *
 * @return list<string>
 */
function searchVocabularyTitles(string $query): array
{
    $titles = [];

    foreach (searchVocabularyIndex()->lookupInSites($query, null) as $hit) {
        $titles[] = mustBeString($hit['title'] ?? null, 'a hit title');
    }

    return $titles;
}

/**
 * A `loupe` index over the entries' title and content, rebuilt from this test's entries.
 *
 * @param  array<string, mixed>  $settings  Settings to add to the index.
 */
function searchVocabularyIndex(array $settings = []): SiteFilteredLoupeIndex
{
    config()->set('statamic.search.indexes.vocabulary', [
        'driver' => 'loupe',
        'searchables' => 'collection:people',
        'fields' => ['title', 'content'],
        'highlight_attributes' => ['title'],
        'highlight_tags' => ['<b>', '</b>'],
        ...$settings,
    ]);

    $index = mustBe(SiteFilteredLoupeIndex::class, Search::index('vocabulary'), 'the vocabulary search index');
    $index->update();

    return $index;
}

beforeEach(function (): void {
    Site::setSites(['default' => ['name' => 'Starfleet Academy', 'url' => '/', 'locale' => 'en_US']]);

    $collection = Collection::make('people');
    $collection->routes('/people/{slug}');
    $collection->sites(['default']);
    $collection->save();

    // A suggestion renders the person's portrait field, which names this container
    Storage::fake('portraits');
    $portraits = mustBe(StatamicAssetContainer::class, AssetContainer::make('portraits'), 'the portraits container');
    $portraits->disk('portraits');
    $portraits->save();
});

it('prepares a query from the stored lists', function (string $typed, string $query, array $synonyms): void {
    /** @var list<string> $synonyms */
    saveUsualSearchVocabulary();

    expect(resolve(SearchVocabulary::class)->prepare($typed, 10))->toEqual(new PreparedQuery($query, $synonyms));
})->with([
    'no listed word' => ['sickbay hours', 'sickbay hours', []],
    'a stop word' => ['the sickbay', 'sickbay', []],
    'only stop words' => ['The Who', 'The Who', []],
    'only stop words and an excluded word' => ['the who -band', 'the who -band', []],
    'a stop word beside a quoted phrase' => ['the "captain\'s log"', '"captain\'s log"', []],
    'one term' => ['kidney', 'kidney', ['"nephrology"', '"renal"']],
    'a term with a final s, capitals and punctuation' => ['Kidneys?', 'Kidneys?', ['"nephrology"', '"renal"']],
    'a term of two words' => ['heart doctor', 'heart doctor', ['"Cardiology"', '"heart care"']],
    'a term of two words among stop words' => ['a heart doctor near me', 'heart doctor', ['"Cardiology"', '"heart care"']],
    'part of a term of two words' => ['heart rate', 'heart rate', []],
    'a term that holds a stop word' => ['ear nose throat', 'ear nose throat', ['"otolaryngology"', '"ENT"']],
    'a term with a stop word typed in it' => ['ear, nose, and throat', 'ear, nose, throat', ['"otolaryngology"', '"ENT"']],
    'a term of two words before another word' => ['heart doctor hours', 'heart doctor hours', ['hours "Cardiology" "heart care"']],
    'a term of two words after another word' => ['pediatric heart doctor', 'pediatric heart doctor', ['pediatric "Cardiology" "heart care"']],
    'a term and another word' => ['pediatric kidney', 'pediatric kidney', ['pediatric "nephrology" "renal"']],
    'two terms of one group' => ['renal kidney', 'renal kidney', ['"nephrology"']],
    'terms of two groups' => ['kidney cardiology', 'kidney cardiology', ['"nephrology" "renal" "heart doctor" "heart care"']],
    'a term and an excluded word' => ['kidney -beans', 'kidney -beans', ['-beans "nephrology" "renal"']],
    'a dash after a term' => ['kidney - ', 'kidney - ', ['"nephrology"', '"renal"']],
    'a dash between words' => ['kidney - beans', 'kidney - beans', ['beans "nephrology" "renal"']],
    'a quoted term' => ['"kidney"', '"kidney"', []],
    'an excluded term' => ['sickbay -kidney', 'sickbay -kidney', []],
    'an unclosed quotation mark' => ['sickbay "kidney', 'sickbay "kidney', []],
    'nothing' => ['', '', []],
    'text that is not valid UTF-8' => ["kidney \xB1", "kidney \xB1", []],
]);

it('leaves out a stop word only as it is listed, not a word it is the plural of', function (string $typed, string $query): void {
    saveSearchVocabulary([], ['does', "what's"]);

    expect(resolve(SearchVocabulary::class)->prepare($typed, 10))->toEqual(new PreparedQuery($query));
})->with([
    'a surname one letter shorter' => ['Jane Doe', 'Jane Doe'],
    'the stop word itself' => ['Does the sickbay', 'the sickbay'],
    'a stop word with a curly apostrophe' => ["what\u{2019}s sickbay", 'sickbay'],
    'a stop word without its apostrophe' => ['whats sickbay', 'sickbay'],
]);

it('leaves out a synonym that would pass the number of words the engine reads', function (int $maxWords, array $synonyms): void {
    saveUsualSearchVocabulary();

    // "ENT" counts as one word and "ear, nose and throat" as four
    expect(resolve(SearchVocabulary::class)->prepare('pediatric otolaryngology', $maxWords)->synonyms)->toBe($synonyms);
})->with([
    'room for both' => [6, ['pediatric "ENT" "ear, nose and throat"']],
    'room for the short one' => [5, ['pediatric "ENT"']],
    'room for none' => [1, []],
]);

it('uses a synonym that fits after one that does not', function (): void {
    saveSearchVocabulary([['terms' => ['ENT', 'ear, nose and throat', 'otolaryngology']]], []);

    expect(resolve(SearchVocabulary::class)->prepare('pediatric ENT', 2)->synonyms)->toBe(['pediatric "otolaryngology"']);
});

it('compares the words of a stored term', function (string $term, string $typed, array $synonyms): void {
    saveSearchVocabulary([['terms' => ['sickbay', $term]]], ['for']);

    expect(resolve(SearchVocabulary::class)->prepare($typed, 10)->synonyms)->toBe($synonyms);
})->with([
    'a stop word in capitals' => ['care FOR hearts', 'care for hearts', ['"sickbay"']],
    'a part with no letters' => ['ears & nose', 'ears nose', ['"sickbay"']],
    'a word of four letters without its final s' => ['ear', 'ears', ['"sickbay"']],
    'a word of three letters with its final s' => ['gas', 'ga', []],
    'quotation marks and spaces around it' => [' heart "care" ', 'sickbay', ['"heart care"']],
    'no letters at all' => ['++', 'sickbay', []],
]);

it('leaves a word in the search when its group has no other term', function (): void {
    saveSearchVocabulary([['terms' => ['kidney', ' ']], ['terms' => ['cardiology', 'heart care']]], []);

    expect(resolve(SearchVocabulary::class)->prepare('kidney cardiology', 10)->synonyms)->toBe(['kidney "heart care"']);
});

it('looks for terms only in the words the engine reads', function (): void {
    saveUsualSearchVocabulary();

    // "kidney" is the third word, so its synonyms are left out and the phrase is not one term
    expect(resolve(SearchVocabulary::class)->prepare('heart doctor kidney', 2))
        ->toEqual(new PreparedQuery('heart doctor kidney', ['"Cardiology"']));
});

it('changes nothing when the lists are absent, empty or malformed', function (mixed $synonyms, mixed $stopWords): void {
    if ($synonyms !== 'absent') {
        saveSearchVocabulary($synonyms, $stopWords);
    }

    expect(resolve(SearchVocabulary::class)->prepare('the kidney', 10))->toEqual(new PreparedQuery('the kidney'));
})->with([
    'no global set' => ['absent', null],
    'no values' => [null, null],
    'empty lists' => [[], []],
    'values that are not lists' => ['kidney', 'the'],
    'rows without a list of terms' => [['kidney', ['id' => 'a'], ['terms' => 'kidney']], [['the'], null, ' ']],
    'a group of one term' => [[['terms' => ['kidney', ' ', '""']]], []],
    'a group of one term and a list' => [[['terms' => ['kidney', ['renal']]]], []],
    'a group of the same term twice' => [[['terms' => ['kidney', 'Kidneys']]], []],
]);

it('searches for both forms of a term, except the one typed', function (string $typed, array $synonyms): void {
    saveSearchVocabulary([['terms' => ['pediatric', 'Pediatrics', 'children', 'Children']]], []);

    expect(resolve(SearchVocabulary::class)->prepare($typed, 10)->synonyms)->toBe($synonyms);
})->with([
    'another term' => ['children', ['"pediatric"', '"Pediatrics"']],
    'one of the forms' => ['pediatrics', ['"children"']],
]);

it('reads a term stored as a number', function (): void {
    saveSearchVocabulary([['terms' => [911, 'emergency']]], []);

    expect(resolve(SearchVocabulary::class)->prepare('emergency', 10)->synonyms)->toBe(['"911"'])
        ->and(resolve(SearchVocabulary::class)->prepare('911', 10)->synonyms)->toBe(['"emergency"']);
});

it('finds entries by any other term of the group', function (string $query): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('nephrology', 'Nephrology');
    searchVocabularyEntry('kidney', 'Kidney Care');
    searchVocabularyEntry('renal', 'Renal Unit');
    searchVocabularyEntry('sickbay', 'Sickbay');

    expect(searchVocabularyTitles($query))->toHaveCount(3)->not->toContain('Sickbay');
})->with(['nephrology', 'kidney', 'renal', 'the kidneys']);

it('ranks an entry with the word typed above an entry with a synonym in the same place', function (string $query, string $first): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('renal', 'Renal');
    searchVocabularyEntry('nephrology', 'Nephrology');
    searchVocabularyEntry('kidney', 'Kidney');

    $hits = searchVocabularyIndex()->lookupInSites($query, null);
    $scores = $hits->pluck('search_score')->all();

    // The first hit also leads by the whole-number score, which is what Statamic sorts by
    expect($hits->pluck('title')->first())->toBe($first)
        ->and($hits)->toHaveCount(3)
        ->and($hits->keys()->all())->toBe([0, 1, 2])
        ->and($scores[0] > $scores[1])->toBeTrue();
})->with([
    ['kidney', 'Kidney'],
    ['nephrology', 'Nephrology'],
    ['renal', 'Renal'],
]);

it('ranks a long phrase in the text above a synonym in the text', function (): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('stellar', 'Stellar Clinic', 'Our otolaryngology team sees patients every day.');
    searchVocabularyEntry('sickbay', 'Sickbay', 'Our ear, nose and throat team sees patients every day.');

    expect(searchVocabularyTitles('ear, nose and throat'))->toBe(['Sickbay', 'Stellar Clinic']);
});

it('ranks an entry named for a synonym above entries that hold one word of the phrase typed', function (): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('doctor', 'Doctor Leonard McCoy');
    searchVocabularyEntry('cardiology', 'Cardiology');
    searchVocabularyEntry('heart-doctor', 'Heart Doctor');

    expect(searchVocabularyTitles('heart doctor near me'))->toBe(['Heart Doctor', 'Cardiology', 'Doctor Leonard McCoy']);
});

it('ranks an entry named for one synonym level with an entry that holds two', function (): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('both', 'Renal and Nephrology Unit');
    searchVocabularyEntry('renal', 'Renal Unit');
    searchVocabularyEntry('nephrology', 'Nephrology Unit');

    // An entry is no better an answer for naming its subject twice
    expect(searchVocabularyIndex()->lookupInSites('kidney', null)->pluck('_rankingScore')->all())
        ->toBe([SiteFilteredLoupeIndex::SYNONYM_WEIGHT, SiteFilteredLoupeIndex::SYNONYM_WEIGHT, SiteFilteredLoupeIndex::SYNONYM_WEIGHT]);
});

it('shares the hits of one lookup between the synonyms of a term', function (): void {
    saveSearchVocabulary([['terms' => ['kidney', 'nephrology', 'renal', 'dialysis', 'transplant']]], []);
    searchVocabularyEntry('unit', 'Nephrology Unit');
    searchVocabularyEntry('clinic', 'Nephrology Clinic');
    searchVocabularyEntry('ward', 'Nephrology Ward');

    // Five hits between four synonyms is two each, rounded up
    expect(searchVocabularyIndex(['hits_per_page' => 5])->lookupInSites('kidney', null))->toHaveCount(2);
});

it('returns an entry that holds both terms once, highlighting the word typed', function (): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('both', 'Kidney and Renal Care');

    $hits = searchVocabularyIndex()->lookupInSites('kidney', null);
    $formatted = mustBeArray($hits->first()['_formatted'] ?? null, 'the formatted hit');

    // The synonym alone would score 0.85
    expect($hits)->toHaveCount(1)
        ->and($formatted['title'] ?? null)->toBe('<b>Kidney</b> and Renal Care')
        ->and($hits->first()['_rankingScore'] ?? null)->toBe(1.0);
});

it('scores an entry by its synonym where that is the better match', function (): void {
    searchVocabularyEntry('cardiology', 'Cardiology', 'Ask a doctor about your visit.');
    $index = searchVocabularyIndex();

    // With no lists, only the word "doctor" in the text matches
    $typed = $index->lookupInSites('heart doctor', null);

    saveUsualSearchVocabulary();
    $synonym = $index->lookupInSites('heart doctor', null);

    expect($synonym)->toHaveCount(1)
        ->and($typed)->toHaveCount(1)
        ->and($typed->first()['_rankingScore'] ?? null)->toBeLessThan(0.8)
        ->and($synonym->first()['_rankingScore'] ?? null)->toEqualWithDelta(SiteFilteredLoupeIndex::SYNONYM_WEIGHT, 0.0001);
});

it('ignores stop words for matching, unless there is nothing else', function (string $query, array $titles): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('sickbay', 'Sickbay');
    searchVocabularyEntry('who', 'Who We Are');

    expect(searchVocabularyTitles($query))->toBe($titles);
})->with([
    'a stop word and another word' => ['who sickbay', ['Sickbay']],
    'only a stop word' => ['who', ['Who We Are']],
]);

it('applies a changed list to an index that was not rebuilt', function (): void {
    searchVocabularyEntry('nephrology', 'Nephrology');
    $index = searchVocabularyIndex();

    expect($index->lookupInSites('kidney', null))->toHaveCount(0);

    saveUsualSearchVocabulary();

    expect($index->lookupInSites('kidney', null))->toHaveCount(1);
});

it('applies the lists to the type-ahead', function (): void {
    saveUsualSearchVocabulary();
    searchVocabularyEntry('nephrology', 'Nephrology');
    searchVocabularyEntry('who', 'Who We Are');
    mustBe(SiteFilteredLoupeIndex::class, Search::index('default'), 'the default search index')->update();

    $response = resolve(SuggestionsController::class)(Request::create('/!/search/suggestions', 'GET', ['q' => 'who kidney']));
    $body = mustBeArray($response->getData(true), 'the suggestions body');

    expect(array_column(mustBeArray($body['results'] ?? null, 'the suggestions'), 'title'))->toBe(['Nephrology']);
});
