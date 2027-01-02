<?php

declare(strict_types=1);

use App\Services\People\BlueprintPublishingReadiness;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;
use UAMSWeb\Aether\People\Contracts\PublishingReadiness;

uses(TestCase::class);

covers(BlueprintPublishingReadiness::class);

/*
|--------------------------------------------------------------------------
| Whether a person holds everything publishing requires (#2489)
|--------------------------------------------------------------------------
|
| `uams-web/aether-people` asks the site before it emails a person for the
| information their profile lacks. Each case builds a person that is never
| saved and asks the class the container gives the add-on.
|
| @command php artisan test --compact tests/Feature/Services/People/BlueprintPublishingReadinessTest.php
*/

/**
 * An unsaved person who holds every field the blueprint requires.
 *
 * @param  array<string, mixed>  $data  Values that replace the complete ones; null removes a field.
 */
function readinessPerson(array $data = []): Entry
{
    /** @var Entry $person */
    $person = EntryFacade::make();
    $person->collection('people');
    $person->locale('default');
    $person->id('readiness-james-kirk');
    $person->slug('james-kirk');
    $person->published(false);
    $person->data(array_filter([
        'title' => 'James Kirk',
        'person_name' => [
            'first_name' => ['text' => 'James'],
            'middle_name' => ['text' => 'Tiberius'],
            'last_name' => ['text' => 'Kirk'],
            'no_generational_suffix' => true,
        ],
        'credentials_query' => false,
        'gender' => 'male',
        'uams_worker_query' => false,
        'clinical_role_query' => false,
        ...$data,
    ], static fn (mixed $value): bool => $value !== null));

    return $person;
}

beforeEach(function (): void {
    if (! CollectionFacade::findByHandle('people')) {
        ContentSubmodule::reportMissing('the `people` collection');
    }
});

it('says a person is ready only once a required field is filled in', function (): void {
    $readiness = app(PublishingReadiness::class);

    expect($readiness->isReady(readinessPerson(['gender' => null])))->toBeFalse()
        ->and($readiness->isReady(readinessPerson()))->toBeTrue();
});

it('counts a required field only while the Control Panel shows it', function (): void {
    $readiness = app(PublishingReadiness::class);

    // `credentials` is required, and shown only when the person is said to hold any
    expect($readiness->isReady(readinessPerson(['credentials_query' => true])))->toBeFalse()
        ->and($readiness->isReady(readinessPerson(['credentials_query' => false])))->toBeTrue();
});

it('refuses an entry that has no blueprint', function (): void {
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('blueprint')->andReturnNull();

    app(PublishingReadiness::class)->isReady($entry);
})->throws(UnexpectedValueException::class, 'The entry has no blueprint to be checked against.');
