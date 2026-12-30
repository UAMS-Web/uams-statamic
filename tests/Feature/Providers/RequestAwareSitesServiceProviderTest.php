<?php

declare(strict_types=1);

use App\Providers\RequestAwareSitesServiceProvider;
use App\Support\Statamic\RequestAwareSites;
use Statamic\Sites\Sites;
use Tests\TestCase;

uses(TestCase::class);

covers(RequestAwareSitesServiceProvider::class);

it('gives the application one shared site list that follows the request', function (): void {
    // The test case may have bound its own site list, so start without one
    app()->offsetUnset(Sites::class);

    (new RequestAwareSitesServiceProvider(app()))->register();

    expect(get_class(app(Sites::class)))->toBe(RequestAwareSites::class)
        ->and(app()->isShared(Sites::class))->toBeTrue();
});
