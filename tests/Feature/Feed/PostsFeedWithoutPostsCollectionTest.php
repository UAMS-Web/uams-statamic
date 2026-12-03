<?php

declare(strict_types=1);

use App\Http\Controllers\Feed\PostsFeedController;
use App\Http\Middleware\ServePostsFeedOnlyWherePostsAreEnabled;
use Mockery\MockInterface;
use Statamic\Facades\Collection;
use Statamic\Http\Controllers\FrontendController;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\get;

/**
 * `{site}/feed.xml` when no `posts` collection exists at all (#1705).
 *
 * The feed route is registered under every site's prefix whether or not the
 * collection exists, because routes no longer read the Stache. So
 * {@see ServePostsFeedOnlyWherePostsAreEnabled} has to hand
 * the request to the front end when the collection is missing, which 404s it as a
 * missing page, rather than let {@see PostsFeedController}
 * serve an empty feed. The isolated Stache starts with no collections.
 *
 * @command  php artisan test --compact tests/Feature/Feed/PostsFeedWithoutPostsCollectionTest.php
 */
uses(StacheIsolatedTestCase::class);

it('hands /feed.xml to the front end when there is no posts collection', function (): void {
    expect(Collection::findByHandle('posts'))->toBeNull();

    // Stand in for the front end: the isolated Stache has no `pages` collection, so
    // Statamic's own 404 page cannot render here
    $this->mock(FrontendController::class, function (MockInterface $frontEnd): void {
        $frontEnd->shouldReceive('index')->once()->andReturn(response('the front end for Uhura', 404));
    });

    get('/feed.xml')
        ->assertNotFound()
        ->assertContent('the front end for Uhura');
});
