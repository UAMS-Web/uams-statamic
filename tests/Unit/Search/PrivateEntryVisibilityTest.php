<?php

declare(strict_types=1);

use App\Scopes\HideUnlistedLocations;
use App\Search\PrivateEntryVisibility;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\Publishing\Support\Entries\PrivateEntryAccess;

/**
 * The type-ahead's private-entry rule (UAMS-Web/uams-statamic#2159).
 *
 * An entry that is not private shows to every reader without asking the access rule,
 * and a private one shows exactly when `PrivateEntryAccess::canView()` says so. A location
 * excluded from the primary location list shows to nobody.
 */
covers(PrivateEntryVisibility::class, HideUnlistedLocations::class);

/**
 * Build the visibility rule over an access double.
 *
 * @param  bool  $isPrivate  What `isPrivate()` answers
 * @param  bool|null  $canView  What `canView()` answers, or null when it must not be asked
 */
function privateEntryVisibility(bool $isPrivate, ?bool $canView): PrivateEntryVisibility
{
    $access = Mockery::mock(PrivateEntryAccess::class);
    $access->shouldReceive('isPrivate')->once()->andReturn($isPrivate);

    if ($canView === null) {
        $access->shouldNotReceive('canView');
    } else {
        $access->shouldReceive('canView')->once()->andReturn($canView);
    }

    return new PrivateEntryVisibility($access);
}

/**
 * An entry of a collection, with what its `hidden_query` switch holds.
 */
function visibilityEntry(string $collection = 'people', mixed $hidden = null): Entry
{
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('collectionHandle')->andReturn($collection);
    $entry->shouldReceive('value')->with('hidden_query')->andReturn($hidden);

    return $entry;
}

it('shows an entry that is not private without asking the access rule', function (): void {
    expect(privateEntryVisibility(isPrivate: false, canView: null)->canView(visibilityEntry()))->toBeTrue();
});

it('shows a private entry to a reader the access rule allows', function (): void {
    expect(privateEntryVisibility(isPrivate: true, canView: true)->canView(visibilityEntry()))->toBeTrue();
});

it('hides a private entry from a reader the access rule refuses', function (): void {
    expect(privateEntryVisibility(isPrivate: true, canView: false)->canView(visibilityEntry()))->toBeFalse();
});

it('hides a location excluded from the primary list without asking the access rule', function (): void {
    $access = Mockery::mock(PrivateEntryAccess::class);
    $access->shouldNotReceive('isPrivate');

    expect(new PrivateEntryVisibility($access)->canView(visibilityEntry('clinical_locations', true)))->toBeFalse();
});

it('shows a listed location, and an entry of another collection with the same value', function (string $collection, mixed $hidden): void {
    expect(privateEntryVisibility(isPrivate: false, canView: null)->canView(visibilityEntry($collection, $hidden)))->toBeTrue();
})->with([
    'switch off' => ['clinical_locations', false],
    'switch never set' => ['clinical_locations', null],
    'another collection' => ['people', true],
]);
