<?php

declare(strict_types=1);

use Illuminate\Support\Collection as SupportCollection;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Collection;
use Statamic\Fields\Blueprint;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;
use UAMSWeb\Aether\CampusWayfinding\Anchors\AnchorDirectory;

/**
 * The content repository defines the collection editors add QR code start points to (#2467).
 *
 * Without it the Control Panel offers no start point, and every posted code reads as not in use.
 *
 * @command  php artisan test --compact tests/Feature/Addons/CampusStartPointCollectionTest.php
 */
uses(TestCase::class);

it('defines the start point collection on the default site, with the add-on\'s fields', function (): void {
    if (! ContentSubmodule::isInitialized()) {
        $this->markTestSkipped('Requires the content/ submodule (the start point collection).');
    }

    $collection = mustBe(
        StatamicCollection::class,
        Collection::find(AnchorDirectory::COLLECTION),
        'the start point collection'
    );

    expect(mustBe(SupportCollection::class, $collection->sites(), 'the sites')->all())->toBe(['default']);

    $blueprint = mustBe(Blueprint::class, $collection->entryBlueprint(), 'the start point blueprint');

    expect($blueprint->hasField('place'))->toBeTrue()
        ->and($blueprint->hasField('code'))->toBeTrue()
        ->and($blueprint->hasField('retired'))->toBeTrue();
})->coversNothing();
