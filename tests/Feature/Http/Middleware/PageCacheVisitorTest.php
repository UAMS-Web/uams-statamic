<?php

declare(strict_types=1);

use App\Http\Middleware\ShareHomepageCache;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\StaticCache;
use Statamic\Facades\User;
use Tests\Support\StacheIsolatedTestCase;
use Tests\Support\ThrowawayRoot;

/**
 * What the page cache keeps and gives out, over real requests for a real entry.
 *
 * @command  php artisan test --compact tests/Feature/Http/Middleware/PageCacheVisitorTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(ShareHomepageCache::class);

beforeEach(function (): void {
    Queue::fake();
    config(['statamic.static_caching.strategy' => 'half', 'cache.default' => 'array']);

    // A page that greets its visitor, with a part that is never saved
    $this->views = storage_path('framework/testing/page-cache-visitor-'.ThrowawayRoot::segment());
    File::ensureDirectoryExists($this->views);
    File::put(
        $this->views.'/page_cache_visitor.antlers.html',
        '<h1>{{ title }}</h1>{{ if logged_in }}<p>Hello, {{ current_user:name }}</p>{{ else }}<p>Hello, guest</p>{{ /if }}'
        .'{{ nocache }}<p>Form for {{ if logged_in }}{{ current_user:name }}{{ else }}a guest{{ /if }}</p>{{ /nocache }}',
    );
    view()->addLocation($this->views);

    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::make('cache_probe');
    $collection->sites(['default']);
    $collection->routes('{slug}');
    $collection->save();

    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('cache_probe');
    $entry->id('cache-probe-page');
    $entry->slug('page');
    $entry->locale('default');
    $entry->published(true);
    $entry->data(['title' => 'Probe page']);
    $entry->template('page_cache_visitor');
    $entry->layout('page_cache_visitor');
    $entry->saveQuietly();

    StaticCache::flush();
});

afterEach(function (): void {
    File::deleteDirectory($this->views);
});

it('gives each visitor their own page, in any order', function (): void {
    $member = User::make();
    if (! $member instanceof FileUser) {
        throw new RuntimeException('Expected a user kept in files.');
    }
    $member->id('probe-member');
    $member->email('probe@example.com');
    $member->data(['name' => 'Probe Member']);
    $member->save();

    // A member, before there is a saved copy
    $this->actingAs($member)->get('/page')
        ->assertOk()
        ->assertSee('Hello, Probe Member')
        ->assertSee('Form for Probe Member')
        ->assertHeader('X-Page-Cache', 'bypassed');

    // Two guests: a new page, then its saved copy
    auth()->logout();
    foreach (['a new page' => false, 'the saved copy' => true] as $saved) {
        $guest = $this->get('/page')->assertOk()->assertSee('Hello, guest')->assertSee('Form for a guest');
        $response = $guest->baseResponse;
        expect($guest->getContent())->not->toContain('Probe Member')
            ->and($response instanceof Response && $response->wasStaticallyCached())->toBe($saved);
    }

    // The member again, now that there is one
    $this->actingAs($member)->get('/page')->assertOk()->assertSee('Hello, Probe Member')->assertSee('Form for Probe Member');
});

it('keeps one copy of a page for both ways to write its address', function (string $first, string $second): void {
    $this->get($first)->assertOk()->assertHeader('X-Page-Cache', 'on');

    $response = $this->get($second)->assertOk()->baseResponse;
    expect($response instanceof Response && $response->wasStaticallyCached())->toBeTrue();
})->with([
    'slash second' => ['/page', '/page/'],
    'slash first' => ['/page/', '/page'],
])->coversNothing();
