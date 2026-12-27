<?php

declare(strict_types=1);

use App\Services\EmailBuilder\Content\ItemText;
use App\Services\EmailBuilder\Content\NewsSource;
use App\Services\EmailBuilder\Content\PublicEntry;
use App\Services\OrphanedAncestors\OrphanedAncestorResolver;
use App\Services\OrphanedAncestors\OrphanedAncestorResult;
use App\Services\PublishDependencies\PublishDependencyResolver;
use App\Services\PublishDependencies\PublishDependencyResult;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Tests\Support\EmailCampaignFixtures as Campaigns;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWebAetherPosts\Services\Posts\NewsSyndicationQueryService;

/**
 * A campaign lists the posts its site shows publicly, syndication included (#2429).
 *
 * @command php artisan test --compact tests/Feature/EmailBuilder/NewsSourceTest.php
 */
uses(StacheIsolatedTestCase::class);
covers(NewsSource::class, PublicEntry::class, ItemText::class);

/**
 * Save a post dated a number of days ago.
 *
 * @param  array<string, mixed>  $data
 */
function emailNewsPost(string $site, string $slug, int $daysAgo = 1, array $data = []): string
{
    return Campaigns::entry('posts', $site, $slug, $data, now()->subDays($daysAgo)->format('Y-m-d-Hi'));
}

beforeEach(function (): void {
    $this->travelTo('2026-12-15 12:00:00');
    Campaigns::sites();
    $sites = ['default', 'news', 'spock', 'sulu'];
    Campaigns::collection('posts', $sites, '/posts/{slug}', dated: true);
    Campaigns::collection('post_categories', $sites);
});

it('lists the newest posts of the sending site with their address, date and summary', function (): void {
    emailNewsPost('spock', 'older', 3);
    emailNewsPost('spock', 'newer', 1, ['title' => 'Warp &amp; <em>Weft</em>', 'excerpt' => '<p>Crystals</p><p>below <140</p>']);
    emailNewsPost('news', 'elsewhere', 2);
    emailNewsPost('sulu', 'helm', 2);

    $selection = Campaigns::select('email_news', 'spock');

    expect(array_column($selection->items, 'url'))->toBe(['http://localhost/spock/posts/newer', 'http://localhost/spock/posts/older'])
        ->and($selection->missing)->toBe(0)
        ->and($selection->items[0]->title)->toBe('Warp & Weft')
        ->and($selection->items[0]->summary)->toBe('Crystals below <140')
        ->and($selection->items[0]->meta)->toBe('December 14, 2026');
});

it('lists the News site posts when that source is chosen, at their own address', function (): void {
    emailNewsPost('spock', 'local', 3);
    emailNewsPost('news', 'syndicated', 1);
    emailNewsPost('sulu', 'helm', 2);

    expect(Campaigns::urls('email_news', 'spock', ['source_sites' => ['news']]))->toBe(['http://localhost/news/posts/syndicated'])
        ->and(Campaigns::urls('email_news', 'spock', ['source_sites' => ['current', 'news']]))
        ->toBe(['http://localhost/news/posts/syndicated', 'http://localhost/spock/posts/local']);
});

it('narrows the newest to the chosen categories', function (): void {
    $category = Campaigns::entry('post_categories', 'spock', 'science');
    emailNewsPost('spock', 'filed', 2, ['post_categories' => [$category]]);
    emailNewsPost('spock', 'unfiled', 1);

    expect(Campaigns::urls('email_news', 'spock', ['categories' => [$category]]))->toBe(['http://localhost/spock/posts/filed']);
});

it('lists three by default and at most ten', function (mixed $limit, int $count): void {
    foreach (range(1, 12) as $number) {
        emailNewsPost('spock', "log-{$number}", $number);
    }

    expect(Campaigns::urls('email_news', 'spock', ['limit' => $limit]))->toHaveCount($count);
})->with(['none' => [null, 3], 'zero' => [0, 1], 'one' => [1, 1], 'numeric text' => ['4', 4], 'eleven' => [11, 10]]);

it('reads past posts it may not list', function (): void {
    foreach (range(1, 25) as $number) {
        emailNewsPost('spock', "locked-{$number}", $number, ['password_protected' => true]);
    }
    emailNewsPost('spock', 'open', 30);

    expect(Campaigns::urls('email_news', 'spock'))->toBe(['http://localhost/spock/posts/open']);
});

it('reads posts twenty at a time, and stops once it has enough or there are no more', function (): void {
    foreach (range(1, 20) as $number) {
        emailNewsPost('spock', "locked-{$number}", $number + 1, ['password_protected' => true]);
    }
    emailNewsPost('spock', 'open', 30);
    $reads = [];
    $this->partialMock(NewsSyndicationQueryService::class)->shouldReceive('query')->andReturnUsing(
        function (array $sites, array $categories, int $limit, int $offset) use (&$reads): Collection {
            /** @var list<string> $sites */
            /** @var list<string> $categories */
            $reads[] = [$limit, $offset];

            return (new NewsSyndicationQueryService)->query($sites, $categories, $limit, $offset);
        },
    );

    expect(Campaigns::urls('email_news', 'spock'))->toBe(['http://localhost/spock/posts/open'])
        ->and($reads)->toBe([[20, 0], [20, 20]]);

    // Enough on the first read
    foreach (range(1, 3) as $number) {
        emailNewsPost('spock', "fresh-{$number}", 1);
    }
    $reads = [];

    expect(Campaigns::urls('email_news', 'spock'))->toHaveCount(3)
        ->and($reads)->toBe([[20, 0]]);
});

it('stops after 200 posts when none may be listed', function (): void {
    $locked = EntryFacade::find(emailNewsPost('spock', 'locked', 1, ['password_protected' => true]));
    $offsets = [];
    $this->partialMock(NewsSyndicationQueryService::class)->shouldReceive('query')->andReturnUsing(
        function (array $sites, array $categories, int $limit, int $offset) use (&$offsets, $locked): Collection {
            $offsets[] = $offset;

            return collect(array_fill(0, $limit, $locked));
        },
    );

    expect(Campaigns::urls('email_news', 'spock'))->toBe([])
        ->and($offsets)->toBe([0, 20, 40, 60, 80, 100, 120, 140, 160, 180]);
});

dataset('hidden posts', [
    'draft' => [['published' => false]],
    'Editors Only' => [['editors_only' => true]],
    'password protected' => [['password_protected' => true]],
    'protected by a scheme' => [['protect' => 'logged_in']],
    'answered with an error page' => [['redirect' => 404]],
    'redirected to something an email cannot link to' => [['redirect' => 'mailto:uhura@example.test']],
    'untitled' => [['title' => '']],
]);

it('leaves out a post visitors cannot open, listed or picked', function (array $data): void {
    /** @var array<string, mixed> $data */
    $hidden = emailNewsPost('spock', 'hidden', 1, $data);
    $open = emailNewsPost('spock', 'open', 2);

    $picked = Campaigns::select('email_news', 'spock', ['picks' => [$hidden, $open]]);

    expect(Campaigns::urls('email_news', 'spock'))->toBe(['http://localhost/spock/posts/open'])
        ->and(array_column($picked->items, 'url'))->toBe(['http://localhost/spock/posts/open'])
        ->and(array_keys($picked->items))->toBe([0])
        ->and($picked->missing)->toBe(1);
})->with('hidden posts');

it('leaves out a post scheduled for later, listed or picked', function (): void {
    $later = emailNewsPost('spock', 'later', -5);

    expect(Campaigns::urls('email_news', 'spock'))->toBe([])
        ->and(Campaigns::select('email_news', 'spock', ['picks' => [$later]])->missing)->toBe(1);
});

it('leaves out an entry the site redirects away from', function (string $class, object $result): void {
    /** @var class-string $class */
    $id = emailNewsPost('spock', 'down');
    $this->partialMock($class)->shouldReceive('resolve')->andReturnUsing(
        fn (Entry $entry): ?object => $entry->slug() === 'down' ? $result : null,
    );

    expect(Campaigns::select('email_news', 'spock', ['picks' => [$id]])->missing)->toBe(1)
        ->and(Campaigns::urls('email_news', 'spock'))->toBe([]);
})->with([
    'a source it depends on is down' => [PublishDependencyResolver::class, new PublishDependencyResult('/', ['Engine'], true)],
    'a parent page is unpublished' => [OrphanedAncestorResolver::class, new OrphanedAncestorResult('/', 'Bridge')],
]);

it('lists picks in order, from this site and the News site only', function (): void {
    $local = emailNewsPost('spock', 'local', 3);
    $syndicated = emailNewsPost('news', 'syndicated', 1);
    $foreign = emailNewsPost('sulu', 'helm', 2);
    $category = Campaigns::entry('post_categories', 'spock', 'science');

    $selection = Campaigns::select('email_news', 'spock', ['picks' => [$local, $foreign, $syndicated, $category, 'gone']]);

    expect(array_column($selection->items, 'url'))->toBe(['http://localhost/spock/posts/local', 'http://localhost/news/posts/syndicated'])
        ->and($selection->missing)->toBe(3);
});

it('cuts a long summary', function (): void {
    emailNewsPost('spock', 'long', 1, ['excerpt' => str_repeat('a', 300)]);

    expect(Campaigns::select('email_news', 'spock')->items[0]->summary)->toBe(str_repeat('a', 200).'...');
});

it('shows the day a timed post has in the display timezone', function (): void {
    config(['statamic.system.display_timezone' => 'America/Chicago']);
    Campaigns::entry('posts', 'spock', 'late', [], '2026-12-14-0200');

    expect(Campaigns::select('email_news', 'spock')->items[0]->meta)->toBe('December 13, 2026');
});

it('compiles a campaign with the open post and without the protected one, though it is picked', function (): void {
    $hidden = emailNewsPost('spock', 'hidden-order', 1, ['password_protected' => true]);
    $open = emailNewsPost('news', 'open-channel', 2);

    $html = Campaigns::compile('email_news', 'spock', ['picks' => [$hidden, $open]]);

    expect($html)->toContain('http://localhost/news/posts/open-channel')
        ->toContain('Open Channel')
        ->not->toContain('hidden-order')
        ->not->toContain('Hidden Order');
});

it('offers picks across sites, source sites and categories', function (): void {
    $fields = array_column(Campaigns::source('email_news')->fields(), 'field', 'handle');

    expect(array_keys($fields))->toBe(['picks', 'source_sites', 'categories'])
        ->and($fields)->each->toHaveKeys(['display', 'instructions'])
        ->and($fields['picks'])->toMatchArray(['type' => 'entries', 'collections' => ['posts'], 'max_items' => 10, 'create' => false, 'select_across_sites' => true])
        ->and($fields['source_sites'])->toMatchArray(['type' => 'checkboxes', 'options' => ['current' => 'This site', 'news' => 'News site'], 'default' => ['current']])
        ->and($fields['categories'])->toMatchArray(['type' => 'entries', 'collections' => ['post_categories'], 'create' => false, 'select_across_sites' => true]);
});
