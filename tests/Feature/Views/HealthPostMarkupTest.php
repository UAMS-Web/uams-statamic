<?php

declare(strict_types=1);

use App\Support\Redirects\DeletedEntryRedirectCapture;
use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Tests\Support\ContentSubmodule;
use Tests\Support\NullDeletedEntryRedirectCapture;
use Tests\TestCase;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

uses(TestCase::class);

/**
 * The article markup and post footer of the sites under /health/
 * (UAMS-Web/uams-statamic#2858, #2870).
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

function healthPostCleanUp(): void
{
    foreach (['posts', 'post_categories', 'pages'] as $collection) {
        foreach (Entry::whereCollection($collection) as $entry) {
            $entry = mustBe(Statamic\Entries\Entry::class, $entry, 'an entry');

            if (str_starts_with(mustBeString($entry->slug() ?? '', 'a slug'), HEALTH_POST_PREFIX)) {
                $entry->delete();
            }
        }
    }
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

    // Deleting a fixture would record a redirect in a global of the shared content
    app()->instance(DeletedEntryRedirectCapture::class, new NullDeletedEntryRedirectCapture);
    healthPostCleanUp();
});

afterEach(fn () => healthPostCleanUp());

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
        ->toMatch('/<header class="entry-header entry-header--default">\s*<h1 class="entry-title" itemprop="headline">Test(&nbsp;| )Post<\/h1>/')
        ->not->toContain('Estimated Reading Time')
        ->not->toContain('Last Modified')
        ->not->toContain('entry-meta-item')
        ->not->toContain('<div class="entry-meta">')
        ->toContain('Posted on')
        ->toContain('January 2, 2026</time>')
        ->toMatch('/Filed Under:\s*<a href="[^"]*'.HEALTH_POST_PREFIX.'category\/" rel="category tag">Test Category<\/a>/');
});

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
});

// Rendered directly: a person is held on the main site only, and the shared writer
// field drops them from a post of another site (UAMS-Web/aether-shared).
it('names the authors it is given in the post footer', function (): void {
    $html = (string) Antlers::parse('{{ partial:layout/wp-post-footer :authors="people" }}', [
        'people' => [
            ['title' => 'First Writer', 'permalink' => '/people/first-writer'],
            ['title' => 'Second Writer', 'permalink' => null],
        ],
        'date' => now()->setDate(2026, 1, 2),
    ], true);

    expect($html)->toMatch('/Posted by\s*<span class="entry-author" itemprop="author"/')
        ->toContain('<a href="/people/first-writer" class="entry-author-link" rel="author" itemprop="url"><span class="entry-author-name" itemprop="name">First Writer</span></a></span>,')
        ->toContain('<span class="entry-author-name" itemprop="name">Second Writer</span></span>')
        ->toContain('January 2, 2026</time>')
        ->not->toContain('Filed Under');
});

it('marks a health page up as a WordPress page', function (): void {
    $page = healthPostFixture('pages', 'health', 'page', ['title' => 'Test Page']);

    $html = healthPostPage($page);

    expect($html)->toMatch('/<article\s+class="[^"]*\bpage type-page status-publish entry\b/')
        ->toMatch('/<h1 class="entry-title" itemprop="headline">/')
        ->not->toContain('entry-footer');
});
