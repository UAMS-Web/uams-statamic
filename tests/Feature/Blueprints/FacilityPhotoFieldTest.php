<?php

declare(strict_types=1);

use Statamic\Assets\Asset;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The photo of a facility on this website's own blueprints (#2710). A hospital wing is a
 * Building Division. The fields come from `uams-web/aether-campus`, a YAML file with no
 * class to cover, so the test declares `coversNothing()`.
 *
 * @command  php artisan test --compact tests/Feature/Blueprints/FacilityPhotoFieldTest.php
 */
it('offers one optional photo on a facility, stored as an image path', function (string $handle): void {
    $blueprint = mustBe(Blueprint::class, BlueprintFacade::in('collections/points_of_interest')->get($handle), "{$handle} blueprint");
    $photo = mustBe(Field::class, $blueprint->field('photo'), "photo field of {$handle}");
    // The picked image exists, without a file of its own
    AssetFacade::shouldReceive('findOrFail')->with('images::wing.jpg')->andReturn((new Asset)->path('wing.jpg'));

    $process = function (mixed $value) use ($photo): mixed {
        $filled = mustBe(Field::class, mustBe(Field::class, $photo->newInstance(), 'a copy of the field')->setValue($value), 'the filled field');

        return mustBe(Field::class, $filled->process(), 'the processed field')->value();
    };

    expect($photo->type())->toBe('assets')
        ->and($photo->get('container'))->toBe('images')
        ->and($photo->isRequired())->toBeFalse()
        ->and($process(null))->toBeNull()
        ->and($process(['images::wing.jpg']))->toBe('wing.jpg');
})->with(['building', 'building_complex', 'building_division'])->coversNothing();
