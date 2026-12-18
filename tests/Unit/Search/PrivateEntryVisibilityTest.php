<?php

declare(strict_types=1);

use App\Search\PrivateEntryVisibility;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\Publishing\Support\Entries\PrivateEntryAccess;

/**
 * The type-ahead's private-entry rule (UAMS-Web/uams-statamic#2159).
 *
 * An entry that is not private shows to every reader without asking the access rule,
 * and a private one shows exactly when `PrivateEntryAccess::canView()` says so.
 */
covers(PrivateEntryVisibility::class);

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

it('shows an entry that is not private without asking the access rule', function (): void {
    expect(privateEntryVisibility(isPrivate: false, canView: null)->canView(Mockery::mock(Entry::class)))->toBeTrue();
});

it('shows a private entry to a reader the access rule allows', function (): void {
    expect(privateEntryVisibility(isPrivate: true, canView: true)->canView(Mockery::mock(Entry::class)))->toBeTrue();
});

it('hides a private entry from a reader the access rule refuses', function (): void {
    expect(privateEntryVisibility(isPrivate: true, canView: false)->canView(Mockery::mock(Entry::class)))->toBeFalse();
});
