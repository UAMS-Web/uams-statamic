<?php

declare(strict_types=1);

use App\Support\ContentRoot;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Tests\Support\ContentSubmodule;
use Tests\Support\EntriesTermsAndTreesIsolatedTestCase;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

uses(EntriesTermsAndTreesIsolatedTestCase::class);

/**
 * The article markup and post footer of the sites under /health/
 * (UAMS-Web/uams-statamic#2858, #2870).
 *
 * The entries and the pages tree are saved into this process's own copy of the content,
 * which the next test starts afresh, so no case has anything to clean up (#2984).
 *
 * @command php artisan test --compact tests/Feature/Views/HealthPostMarkupTest.php
 */
const HEALTH_POST_PREFIX = 'zz-health-post-test-';

/**
 * @param  array<string, mixed>  $data
 */
function healthPostFixture(string $collection, string $site, string $slug, array $data, ?string $date = null): Statamic\Entries\Entry
{
    $entry = mustBe(Statamic\Entries\Entry::class, Entry::make(), 'a new entry');
    $entry->collection($collection);
    $entry->locale($site);
    $entry->slug(HEALTH_POST_PREFIX.$slug);
    $entry->published(true);

    if ($date !== null) {
        $entry->date($date);
    }

    $entry->data($data);
    $entry->save();

    return $entry;
}

/** The page at an address as a guest is served it. */
function healthPostPage(Statamic\Entries\Entry $entry): string
{
    withoutVite();

    return (string) get(mustBeString($entry->url(), 'the post address'))->assertOk()->getContent();
}

beforeEach(function (): void {
    if (Collection::findByHandle('posts') === null) {
        ContentSubmodule::reportMissing('posts collection');
    }
});

it('prints a health post as WordPress marks it up', function (): void {
    $category = healthPostFixture('post_categories', 'health', 'category', ['title' => 'Test Category']);
    $post = healthPostFixture('posts', 'health', 'post', [
        'title' => 'Test Post',
        'blueprint' => 'post',
        'post_categories' => [$category->id()],
    ], '2026-01-02-1800');

    $html = healthPostPage($post);

    expect($html)->toMatch('/<article\s+class="[^"]*\bpost type-post\b[^"]*"/')
        ->toMatch('/<article\s+class="[^"]*\bformat-standard category-'.HEALTH_POST_PREFIX.'category\b/')
        ->toMatch('/<header class="entry-header entry-header--default">\s*<h1 class="entry-title" itemprop="https:\/\/schema.org\/headline">Test(&nbsp;| )Post<\/h1>/')
        ->not->toContain('Estimated Reading Time')
        ->not->toContain('Last Modified')
        ->not->toContain('entry-meta-item')
        ->not->toContain('<div class="entry-meta">')
        ->toContain('Posted on')
        ->toContain('January 2, 2026</time>')
        ->toMatch('/Filed Under:\s*<a href="[^"]*'.HEALTH_POST_PREFIX.'category\/" rel="category tag">Test Category<\/a>/');
})->coversNothing();

it('keeps the layout of a post on a site outside /health/', function (): void {
    $person = null;

    foreach (Entry::whereCollection('people') as $candidate) {
        $candidate = mustBe(Statamic\Entries\Entry::class, $candidate, 'a person');

        if ($candidate->published()) {
            $person = $candidate;
            break;
        }
    }

    if ($person === null) {
        ContentSubmodule::reportNoQualifyingContent('No published person in the content fixture.');
    }

    $post = healthPostFixture('posts', 'default', 'elsewhere', [
        'title' => 'Test Post',
        'blueprint' => 'post',
        'hide_creator_query' => false,
        'creator' => ['writer' => [$person->id()]],
    ], '2026-01-02-1800');

    $html = healthPostPage($post);

    expect($html)->toMatch('/<article\s+class="[^"]*\bposts type-posts\b[^"]*"/')
        ->toContain('<hgroup class="entry-title">')
        ->toContain('Published:')
        ->toContain('Writer:')
        ->not->toContain('entry-footer');
})->coversNothing();

// Rendered directly: a person is held on the main site only, and the shared writer
// field drops them from a post of another site (UAMS-Web/aether-shared).
it('names the authors it is given in the post footer', function (): void {
    $html = (string) Antlers::parse('{{ partial:layout/wp-post-footer :authors="people" }}', [
        'people' => [
            ['title' => 'First Writer', 'permalink' => '/people/first-writer'],
            ['title' => 'Second Writer', 'permalink' => null],
        ],
        'date' => now()->setDate(2026, 1, 2)->setTime(18, 0),
    ], true);

    expect($html)->toMatch('/Posted by\s*<span class="entry-author" itemprop="https:\/\/schema.org\/author"/')
        ->toContain('<a href="/people/first-writer" class="entry-author-link" rel="author" itemprop="url"><span class="entry-author-name" itemprop="name">First Writer</span></a></span>,')
        ->toContain('<span class="entry-author-name" itemprop="name">Second Writer</span></span>')
        ->toContain('January 2, 2026</time>')
        ->not->toContain('Filed Under');
})->coversNothing();

it('marks a health page up as a WordPress page', function (): void {
    $page = healthPostFixture('pages', 'health', 'page', ['title' => 'Test Page']);

    $html = healthPostPage($page);

    expect($html)->toMatch('/<article\s+class="[^"]*\bpage type-page status-publish entry\b/')
        ->toMatch('/<h1 class="entry-title" itemprop="https:\/\/schema.org\/headline">/')
        ->not->toContain('entry-footer');
})->coversNothing();

/**
 * The article of a post with the given credits, rendered directly: a credit cannot
 * be stored on a health post (UAMS-Web/aether-shared#150).
 *
 * @param  array<string, list<string>>  $credits  the names credited in each role
 */
function healthPostArticle(array $credits, string $siteUrl = 'http://uams-statamic.test/health'): string
{
    $creator = [];

    foreach ($credits as $role => $names) {
        $creator[$role] = array_map(
            fn (string $name): array => ['id' => $name, 'title' => $name, 'permalink' => null],
            $names,
        );
    }

    return (string) Antlers::parse('{{ partial:layout/article }}Body{{ /partial:layout/article }}', [
        'site' => ['url' => $siteUrl],
        'collection' => 'posts',
        'blueprint' => 'post',
        'title_options' => 'normal',
        'title' => 'Test Post',
        'date' => now()->setDate(2026, 1, 2)->setTime(18, 0),
        'hide_creator_query' => false,
        'creator' => $creator,
    ], true);
}

/** The words of a piece of markup, on one line. */
function healthPostText(string $html): string
{
    return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
}

it('names the writers of a health post in the footer only', function (): void {
    $text = healthPostText(healthPostArticle(['writer' => ['Ada Writer']]));

    expect($text)->toContain('Posted by Ada Writer on January 2, 2026')
        ->not->toContain('Writer:')
        ->and(substr_count($text, 'Ada Writer'))->toBe(1);
})->coversNothing();

it('names a person credited twice once', function (): void {
    $text = healthPostText(healthPostArticle(['writer' => ['Ada Writer'], 'generic_creator' => ['Ada Writer']]));

    expect(substr_count($text, 'Ada Writer'))->toBe(1);
})->coversNothing();

it('leaves every credit under the title where a post has more than writers', function (array $credits): void {
    /** @var array<string, list<string>> $credits */
    $text = healthPostText(healthPostArticle($credits));

    expect($text)->toContain('Posted on January 2, 2026')
        ->toContain('Eve Editor')
        ->and(substr_count($text, 'Ada Writer'))->toBe(1)
        ->and(substr_count($text, 'Eve Editor'))->toBe(1);
})->coversNothing()->with([
    'a writer and an editor' => [['writer' => ['Ada Writer'], 'editor' => ['Eve Editor']]],
    'a generic creator as well' => [['writer' => ['Ada Writer'], 'editor' => ['Eve Editor'], 'generic_creator' => ['Gus Creator']]],
]);

it('does not take the health professions sites for health sites', function (): void {
    expect(healthPostArticle([], 'http://uams-statamic.test/health-professions'))
        ->not->toContain('entry-footer')
        ->toContain('<hgroup class="entry-title">');
})->coversNothing();

it('saves its entries and the pages tree outside the shared content', function (): void {
    $shared = ContentRoot::path(Config::string('app.env'));
    $tree = $shared.'/trees/collections/health/pages.yaml';
    $before = File::exists($tree) ? File::hash($tree) : null;

    $saved = [
        healthPostFixture('post_categories', 'health', 'category', ['title' => 'Test Category']),
        healthPostFixture('posts', 'health', 'post', ['title' => 'Test Post', 'blueprint' => 'post'], '2026-01-02-1800'),
        healthPostFixture('pages', 'health', 'page', ['title' => 'Test Page']),
    ];

    /** @var EntriesTermsAndTreesIsolatedTestCase $this */
    $copy = str_replace('\\', '/', $this->isolatedContentRoot);

    foreach ($saved as $entry) {
        $path = str_replace('\\', '/', mustBeString($entry->path(), 'the saved path'));

        // Saved in the copy, and at the same place in the shared content nothing
        expect($path)->toStartWith($copy.'/collections/')
            ->and($path)->toBeFile()
            ->and($shared.substr($path, strlen($copy)))->not->toBeFile();
    }

    expect(File::exists($tree) ? File::hash($tree) : null)->toBe($before);
})->coversNothing();
