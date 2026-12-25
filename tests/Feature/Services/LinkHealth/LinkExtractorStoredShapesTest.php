<?php

declare(strict_types=1);

use App\Services\LinkHealth\FieldTreeWalker;
use App\Services\LinkHealth\LinkClassifier;
use App\Services\LinkHealth\LinkExtractor;
use App\Services\LinkHealth\LinkSourceWalker;
use App\Services\LinkHealth\LinkValueCollector;
use Statamic\Entries\Collection;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Tests\Support\StacheIsolatedTestCase;

/**
 * How {@see LinkExtractor} handles stored values that are not the shape a field expects, and the
 * fieldtypes it reads as relations (#906).
 *
 * Each malformed item comes before a well-formed one, so the walk is shown to skip it and carry
 * on rather than stop.
 *
 * @command  php artisan test --compact tests/Feature/Services/LinkHealth/LinkExtractorStoredShapesTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(LinkExtractor::class, LinkSourceWalker::class, FieldTreeWalker::class, LinkValueCollector::class);

const LXS_COLLECTION = 'lxs_pages';
const LXS_KNOWN_ID = 'lxs-known-entry';

/**
 * Persist a fixture entry, bypassing save listeners, and return the values the extractor found,
 * keyed by location.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, string>
 */
function lxsExtract(array $data): array
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->collection(LXS_COLLECTION);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->id('lxs-1');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->slug('lxs-1');
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->data($data);
    $entry->saveQuietly();

    $found = [];

    foreach ((new LinkExtractor(new LinkClassifier(['www.uams.edu'], [LXS_KNOWN_ID => true])))->extract() as $occurrence) {
        $found[$occurrence->location()] = $occurrence->value;
    }

    return $found;
}

beforeEach(function (): void {
    /** @var Collection $collection */
    $collection = CollectionFacade::make(LXS_COLLECTION);
    $collection->save();

    /** @var Statamic\Fields\Blueprint $blueprint */
    $blueprint = Blueprint::make('lxs_page');
    /** @var Statamic\Fields\Blueprint $blueprint */
    $blueprint = $blueprint->setNamespace('collections.'.LXS_COLLECTION);
    /** @var Statamic\Fields\Blueprint $blueprint */
    $blueprint = $blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'go', 'field' => ['type' => 'link']],
        ['handle' => 'related', 'field' => ['type' => 'entries']],
        ['handle' => 'files', 'field' => ['type' => 'assets']],
        ['handle' => 'topics', 'field' => ['type' => 'terms']],
        ['handle' => 'indexed', 'field' => ['type' => 'terms_search_index']],
        ['handle' => 'owners', 'field' => ['type' => 'users']],
        ['handle' => 'blocks', 'field' => ['type' => 'replicator', 'sets' => [
            'main' => ['sets' => [
                'cta' => ['fields' => [['handle' => 'url', 'field' => ['type' => 'text']]]],
            ]],
        ]]],
        ['handle' => 'body', 'field' => ['type' => 'bard']],
    ]]]]]]);
    $blueprint->save();
});

it('skips a replicator set that is not an array, has no type or names an undeclared set, and walks on', function (): void {
    $found = lxsExtract([
        'blocks' => [
            'not a set',
            ['url' => 'https://example.com/untyped'],
            ['type' => 'undeclared', 'url' => 'https://example.com/undeclared'],
            ['type' => 'cta', 'url' => 'https://example.com/kept'],
        ],
    ]);

    expect($found)->toBe(['blocks.3.cta.url' => 'https://example.com/kept']);
});

it('skips a Bard node or mark that is not an array, and a mark that is not a link, and walks on', function (): void {
    $found = lxsExtract([
        'body' => [
            'not a node',
            ['type' => 'paragraph', 'marks' => [
                'not a mark',
                ['type' => 'bold'],
                ['type' => 'link', 'attrs' => ['href' => 'https://example.com/marked']],
            ]],
        ],
    ]);

    expect($found)->toBe(['body.1' => 'https://example.com/marked']);
});

it('scrapes a Bard value saved as HTML', function (): void {
    $found = lxsExtract(['body' => '<p><a href="https://example.com/html">see</a></p>']);

    expect($found)->toBe(['body' => 'https://example.com/html']);
});

it('reads nothing from a link value that is neither a string nor a list', function (): void {
    expect(lxsExtract(['go' => 42]))->toBe([]);
});

it('reads a URL stored in every relation fieldtype', function (): void {
    $found = lxsExtract([
        'related' => ['https://example.com/related'],
        'files' => ['https://example.com/files'],
        'topics' => ['https://example.com/topics'],
        'indexed' => ['https://example.com/indexed'],
        'owners' => ['https://example.com/owners'],
    ]);

    expect($found)->toBe([
        'related.0' => 'https://example.com/related',
        'files.0' => 'https://example.com/files',
        'topics.0' => 'https://example.com/topics',
        'indexed.0' => 'https://example.com/indexed',
        'owners.0' => 'https://example.com/owners',
    ]);
});

it('reads a bare entry id as a relation only in an entries field', function (): void {
    $found = lxsExtract([
        'related' => [LXS_KNOWN_ID],
        'files' => [LXS_KNOWN_ID],
        'topics' => [LXS_KNOWN_ID],
        'indexed' => [LXS_KNOWN_ID],
        'owners' => [LXS_KNOWN_ID],
    ]);

    expect($found)->toBe(['related.0' => LXS_KNOWN_ID]);
});
