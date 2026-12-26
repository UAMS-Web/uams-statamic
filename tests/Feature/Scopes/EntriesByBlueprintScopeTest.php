<?php

declare(strict_types=1);

use App\Scopes\EntriesByBlueprint;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Facades\Blueprint;
use Statamic\Fields\Blueprint as FieldsBlueprint;
use Statamic\Query\Builder;
use Tests\TestCase;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * @covers \App\Scopes\EntriesByBlueprint
 *
 * Mutation: 100% on App\Scopes\EntriesByBlueprint (27 mutants, --covered-only).
 *
 * @command  php artisan test --compact tests/Feature/Scopes/EntriesByBlueprintScopeTest.php
 */
it('skips the filter when no recognized handle', function () {
    $scope = new EntriesByBlueprint;
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('whereIn')->never();

    $scope->apply(
        $query,
        [
            'queryScopes' => [
                'other_scope',
            ],
        ]
    );
});

it('filters by a single blueprint', function () {
    $scope = new EntriesByBlueprint;
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('whereIn')
        ->once()
        ->with('blueprint', ['parking_facility'])
        ->andReturnSelf();

    $scope->apply(
        $query,
        [
            'queryScopes' => [
                'entries_by_blueprint_parking_facility',
            ],
        ]
    );
});

it('filters to the clinical_expertise blueprint (related-AoE picker)', function () {
    $scope = new EntriesByBlueprint;
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('whereIn')
        ->once()
        ->with('blueprint', ['clinical_expertise'])
        ->andReturnSelf();

    $scope->apply(
        $query,
        [
            'queryScopes' => [
                'entries_by_blueprint_clinical_expertise',
            ],
        ]
    );
});

it('unions multiple blueprints', function () {
    $scope = new EntriesByBlueprint;
    $query = Mockery::mock(Builder::class);
    // The location `building` picker allows Building Complex + Building.
    $query->shouldReceive('whereIn')
        ->once()
        ->with('blueprint', ['building_complex', 'building'])
        ->andReturnSelf();

    $scope->apply(
        $query,
        [
            'queryScopes' => [
                'entries_by_blueprint_building_complex',
                'entries_by_blueprint_building',
            ],
        ]
    );
});

it('ignores unknown blueprint suffixes', function () {
    $scope = new EntriesByBlueprint;
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('whereIn')->never();

    $scope->apply(
        $query,
        [
            'queryScopes' => [
                'entries_by_blueprint_nonexistent',
            ],
        ]
    );
});

it('derives exactly the opt-in collections blueprints, excluding content pages', function () {
    // The recognized set is derived from the `points_of_interest` + `clinical_expertise`
    // blueprints on disk (minus the shared content pages), not a literal — so a
    // regression that let `basic_page` / `landing_page` through would fail here.
    expect(EntriesByBlueprint::recognizedBlueprints())->toEqualCanonicalizing([
        'building_complex',
        'building',
        'building_division',
        'parking_facility',
        'parking_division',
        'point_of_interest',
        'clinical_expertise',
    ]);
});

it('registers one alias per recognized blueprint and never a content page', function () {
    $aliases = EntriesByBlueprint::aliases();

    foreach (EntriesByBlueprint::recognizedBlueprints() as $blueprint) {
        expect($aliases)->toContain('entries_by_blueprint_'.$blueprint);
    }

    expect($aliases)->toHaveCount(\count(EntriesByBlueprint::recognizedBlueprints()))
        ->and($aliases)->not->toContain('entries_by_blueprint_basic_page')
        ->and($aliases)->not->toContain('entries_by_blueprint_landing_page');
});

/**
 * A blueprint stand-in that reports only its handle.
 */
function entriesByBlueprintStub(?string $handle): FieldsBlueprint
{
    /** @var FieldsBlueprint&MockInterface $blueprint */
    $blueprint = Mockery::mock(FieldsBlueprint::class);
    $blueprint->shouldReceive('handle')->andReturn($handle);

    return $blueprint;
}

it('derives the recognized set past a handleless or content-page blueprint, once per handle', function () {
    Blueprint::shouldReceive('in')
        ->with('collections/points_of_interest')
        ->andReturn(collect([
            entriesByBlueprintStub(null),
            entriesByBlueprintStub('building'),
            entriesByBlueprintStub('basic_page'),
            entriesByBlueprintStub('parking_facility'),
        ]));
    Blueprint::shouldReceive('in')
        ->with('collections/clinical_expertise')
        ->andReturn(collect([
            entriesByBlueprintStub('landing_page'),
            entriesByBlueprintStub('building'),
            entriesByBlueprintStub('clinical_expertise'),
        ]));

    expect(EntriesByBlueprint::recognizedBlueprints())->toBe([
        'building',
        'parking_facility',
        'clinical_expertise',
    ]);
});

it('keeps reading handles after one it skips', function (mixed $skipped) {
    $scope = new EntriesByBlueprint;
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('whereIn')
        ->once()
        ->with('blueprint', ['parking_facility'])
        ->andReturnSelf();

    $scope->apply(
        $query,
        [
            'queryScopes' => [
                $skipped,
                'entries_by_blueprint_parking_facility',
            ],
        ]
    );
})->with([
    'a non-string' => [5],
    'another scope' => ['other_scope'],
]);

it('passes each requested blueprint once, as a list', function () {
    $scope = new EntriesByBlueprint;
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('whereIn')
        ->once()
        ->with('blueprint', Mockery::on(fn (mixed $blueprints): bool => $blueprints === ['parking_facility', 'building']))
        ->andReturnSelf();

    $scope->apply(
        $query,
        [
            'queryScopes' => [
                'entries_by_blueprint_parking_facility',
                'entries_by_blueprint_parking_facility',
                'entries_by_blueprint_building',
            ],
        ]
    );
});
