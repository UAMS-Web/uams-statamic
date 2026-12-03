<?php

declare(strict_types=1);

use App\Http\Controllers\Feed\PostsFeedController;
use App\Http\Middleware\ServePostsFeedOnlyWherePostsAreEnabled;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Collection;
use Statamic\Facades\Stache;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

/**
 * The application boots when the Stache cache holds a `posts` collection whose class
 * can no longer be loaded (#1705).
 *
 * That is the state removing an add-on that binds its own collection class leaves
 * behind. `routes/web.php` used to read the `posts` collection while routes loaded,
 * to choose the sites that get `feed.xml`, so every boot, console commands included,
 * threw on the incomplete object and even `php artisan cache:clear` could not run.
 * The feed route is now registered under every site's prefix and the choice is made
 * per request ({@see ServePostsFeedOnlyWherePostsAreEnabled}), so
 * booting reads no collection. The case needs the content submodule for the real
 * `posts` collection, and skips without it, as PostsFeedRouteTest does.
 *
 * @command  php artisan test --compact tests/Feature/Feed/PostsFeedRouteBootTest.php
 */
uses(TestCase::class);

it('boots and registers the feed routes when the cached posts collection has a class nothing can load', function (): void {
    $posts = Collection::findByHandle('posts');

    if ($posts === null) {
        ContentSubmodule::reportMissing('posts collection');
    }

    // Recache `posts` under a class name no autoloader can find, as a removed add-on leaves it
    $cacheKey = 'stache::items::collections::posts';
    $loadable = get_class($posts);
    $missing = 'Gone\\Kirk\\Entries\\Collection';
    $serialized = serialize($posts);
    $stale = unserialize(str_replace(
        'O:'.strlen($loadable).':"'.$loadable.'"',
        'O:'.strlen($missing).':"'.$missing.'"',
        $serialized,
    ), ['allowed_classes' => false]);

    expect($stale)->toBeInstanceOf(__PHP_Incomplete_Class::class);

    Stache::cacheStore()->forever($cacheKey, $stale);

    try {
        // Boot again, routes included, over the stale entry
        $this->refreshApplication();

        expect(Route::getRoutes()->getByAction(PostsFeedController::class))->not->toBeNull()
            ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => str_ends_with($route->uri(), 'feed.xml'))->count())->toBeGreaterThan(1);
    } finally {
        // Put the loadable collection back for the rest of this worker's tests
        Stache::cacheStore()->forever($cacheKey, unserialize($serialized));
    }
});
