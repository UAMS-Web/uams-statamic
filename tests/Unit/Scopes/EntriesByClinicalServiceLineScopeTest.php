<?php

declare(strict_types=1);

use App\Scopes\EntriesByClinicalServiceLine;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Query\Builder;

uses(MockeryPHPUnitIntegration::class);

/**
 * @covers \App\Scopes\EntriesByClinicalServiceLine
 *
 * @command  php artisan test --compact tests/Unit/Scopes/EntriesByClinicalServiceLineScopeTest.php
 */
it('keeps service lines and organizations marked selectable, in one nested group', function () {
    $nested = Mockery::mock(Builder::class);
    $nested->shouldReceive('where')
        ->once()
        ->with('organization_role', 'service_line')
        ->ordered()
        ->andReturnSelf();
    $nested->shouldReceive('orWhere')
        ->once()
        ->with('clinical_service_line_selectable_query', true)
        ->ordered()
        ->andReturnSelf();

    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('where')
        ->once()
        ->with(Mockery::on(static function (mixed $callback) use ($nested): bool {
            // Only a closure is a nested group; anything else fails the match.
            if (! $callback instanceof Closure) {
                return false;
            }

            // Run the group against the nested builder so its two conditions are checked.
            $callback($nested);

            return true;
        }))
        ->andReturnSelf();

    (new EntriesByClinicalServiceLine)->apply($query, []);
});
