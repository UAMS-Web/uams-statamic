<?php

declare(strict_types=1);

use App\Services\Assets\GeographicLocationMatcher;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Tests\TestCase;

uses(TestCase::class);

covers(GeographicLocationMatcher::class);

/**
 * The title of the entry a place matches, or null.
 */
function matchedLocation(?string $city, ?string $state, ?string $country): ?string
{
    $id = (new GeographicLocationMatcher)->match($city, $state, $country);

    return $id === null ? null : mustBeString(mustBe(Entry::class, EntryFacade::find($id), 'the matched entry')->value('title'), 'the title');
}

/**
 * These read the site's own locations, since the match depends on how their records are linked.
 *
 * @command  php artisan test --compact tests/Feature/Services/Assets/GeographicLocationMatcherTest.php
 */
it('matches a place on the list', function (?string $city, ?string $state, ?string $country, string $expected): void {
    expect(matchedLocation($city, $state, $country))->toBe($expected);
})->with([
    'a city in its state' => ['Little Rock', 'Arkansas', null, 'Little Rock'],
    'a city whose record names its county' => ['Fayetteville', 'Arkansas', 'United States', 'Fayetteville'],
    'a city in two counties' => ['Springdale', 'AR', 'USA', 'Springdale'],
    'other case and spaces' => [' little rock ', 'ARKANSAS', 'us', 'Little Rock'],
    'another dash' => ['Helena-West Helena', 'Arkansas', null, 'Helena–West Helena'],
    'a state' => [null, 'Arkansas', 'United States', 'Arkansas'],
    'a country' => [null, null, 'United States', 'United States of America'],
]);

it('drops a place that is not an exact match', function (?string $city, ?string $state, ?string $country): void {
    expect(matchedLocation($city, $state, $country))->toBeNull();
})->with([
    'a city in another state' => ['Fayetteville', 'North Carolina', 'United States'],
    'a city without a state' => ['Springdale', null, 'United States'],
    'a city not on the list, though its state is' => ['Conway', 'Arkansas', 'United States'],
    'a longer name' => ['North Little Rock', 'Arkansas', null],
    'a state not on the list, though its country is' => [null, 'Texas', 'United States'],
    'another country' => ['Little Rock', 'Arkansas', 'Canada'],
    'nothing' => [null, null, null],
    'spaces' => [' ', '', null],
]);
