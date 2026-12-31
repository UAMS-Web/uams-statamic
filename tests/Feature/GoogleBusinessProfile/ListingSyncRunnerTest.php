<?php

declare(strict_types=1);

use App\Support\ListingsManagement\ClinicalProviderEligibility;
use App\Support\ListingsManagement\ClinicSpecialHoursSource;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use Statamic\Facades\Collection;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\GlobalSet as StatamicGlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Clinical\Locations\SystemLocationClosures;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SpecialHours;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\DispatchListingSync;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;

uses(StacheIsolatedTestCase::class);

covers(ClinicSpecialHoursSource::class, ClinicalProviderEligibility::class);

beforeEach(function (): void {
    foreach (['clinical_locations', 'people'] as $name) {
        $collection = Collection::make($name);
        $collection->sites(['default']);
        $collection->save();
    }

    // A live write needs a marker file outside the site's folder that names the folder
    $this->productionMarker = (string) tempnam(sys_get_temp_dir(), 'listing-marker-');
    file_put_contents($this->productionMarker, base_path());

    config()->set([
        'app.url' => 'https://sync.example.test',
        'cache.default' => 'array',
        'queue.default' => 'database',
        'aether-listings-management.state_path' => $this->fakeStacheDirectory.'/listing-state',
        'aether-listings-management.production_host' => 'sync.example.test',
        'aether-listings-management.production_marker' => $this->productionMarker,
        'aether-listings-management.credentials' => ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh'],
        'aether-listings-management.modes' => ['uams' => 'live'],
        'aether-listings-management.silos' => ['uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']]],
        'aether-listings-management.mapping.location.street' => 'street',
        'aether-listings-management.mapping.location.city' => 'city',
        'aether-listings-management.mapping.location.state' => 'state',
        'aether-listings-management.mapping.location.postal_code' => 'postal',
        'clinical_provider_profile' => ['paths' => [[['field' => 'clinical_role_query', 'operator' => 'equals', 'value' => true]]]],
    ]);
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'UAMS Health', 'url' => 'https://uamshealth.com/', 'locale' => 'en_US'],
    ]);
    Http::preventStrayRequests();
});

afterEach(function (): void {
    @unlink($this->productionMarker);
});

/** @param array<string, mixed> $fields */
function listingSyncFixture(string $collection, string $slug, array $fields = []): Entry
{
    $entry = new Entry;
    $entry->collection($collection);
    $entry->id($collection.'-'.$slug);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published(true);
    $entry->data($fields + ['title' => ucfirst($slug)]);
    $entry->saveQuietly();

    return $entry;
}

/** @param array<string, list<array<string, mixed>>> $groups */
function fakeListingSyncGoogle(array $groups, int $patchStatus = 200): void
{
    Http::fake(static function (Request $request) use ($groups, &$patchStatus) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/token') {
            return Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]);
        }

        if ($path === '/v1/accounts') {
            return Http::response(['accounts' => array_map(
                static fn (string $account): array => ['name' => $account, 'type' => 'LOCATION_GROUP'],
                array_keys($groups),
            )]);
        }

        if (\is_string($path) && preg_match('~\A/v1/(accounts/[0-9]+)/locations\z~', $path, $match) === 1) {
            if ($request->method() === 'POST') {
                return Http::response(['name' => 'locations/100']);
            }

            return Http::response(['locations' => $groups[$match[1]] ?? []]);
        }

        if (\is_string($path)) {
            foreach ($groups as $listings) {
                foreach ($listings as $listing) {
                    if ($path === '/v1/'.Values::str($listing['name'] ?? null)) {
                        if ($request->method() === 'PATCH' && $patchStatus !== 200) {
                            $failed = Http::response(['error' => ['message' => 'Per-minute limit']], $patchStatus);
                            $patchStatus = 200;

                            return $failed;
                        }

                        return Http::response($listing);
                    }
                }
            }
        }

        throw new RuntimeException('Unexpected Google request '.$request->url());
    });
}

/** @return array<string, mixed> */
function listingSyncPersonName(): array
{
    return [
        'first_name' => ['text' => 'Jane'],
        'last_name' => ['text' => 'Doe'],
        'no_middle_name' => true,
        'no_nickname' => true,
        'no_generational_suffix' => true,
    ];
}

it('uses the review match for the same provider listing and skips unchanged settled inputs', function (): void {
    listingSyncFixture('clinical_locations', 'west');
    $person = listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle([
        'accounts/101' => [],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    expect(app(ReviewListingLookup::class)->entriesFor('accounts/102/locations/2'))
        ->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => 'people-jane']);

    $runner = app(ListingSyncRunner::class);
    $runner->run('people-jane');
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/2')
        && str_starts_with(Values::str($request['websiteUri']), 'https://uamshealth.com/provider/jane/'));
    $count = Http::recorded()->count();

    $runner->run('people-jane');
    Http::assertSentCount($count);

    $person->set('bio_clinical_short', 'Updated provider bio.');
    $person->saveQuietly();

    $runner->run('people-jane');
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(2);
});

it('debounces two saves and scheduled publication into one delayed job', function (): void {
    $entry = listingSyncFixture('clinical_locations', 'west');
    Bus::fake([SyncListingEntry::class]);
    $listener = app(DispatchListingSync::class);
    $listener->handle(new EntrySaved($entry));
    $listener->handle(new EntrySaved($entry));
    $listener->handle(new EntryScheduleReached($entry));

    Bus::assertDispatchedTimes(SyncListingEntry::class, 1);
    Bus::assertDispatched(SyncListingEntry::class, static fn (SyncListingEntry $job): bool => $job->entryId === 'clinical_locations-west' && $job->delay === 20);
});

it('lets updates through while a create is paused and releases the job until the pause ends', function (): void {
    listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('clinical_locations', 'east', ['street' => '1 Main St', 'city' => 'Little Rock', 'state' => 'AR', 'postal' => '72201']);
    $person = listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-east', 'clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle([
        'accounts/101' => [],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    $items = app(ListingSyncEntries::class)->items($person);
    expect(array_column($items, 'storeCode'))->toBe(['jane_east', 'jane_west'])
        ->and($items[0]->fields)->toHaveKeys(['title', 'storefrontAddress', 'categories']);

    $resume = time() + 120;
    app(CreateQuotaStore::class)->pauseUntil($resume);
    $job = new SyncListingEntry('people-jane');
    $job->withFakeQueueInteractions();
    $job->handle(app(ListingSyncRunner::class));
    $job->assertReleased();

    $queue = Queue::connection();
    if (! $queue instanceof DatabaseQueue) {
        throw new RuntimeException('The test needs the database queue.');
    }

    expect($queue->getJobTries($job))->toBe(0)
        ->and(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(1);

    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/locations'));
    Cache::forget('gbp-listings:create-pause');
    $job->handle(app(ListingSyncRunner::class));
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && ($request->data()['storeCode'] ?? null) === 'jane_east');
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(1);
});

it('waits for the shared lock and repeats dry runs off the production host without writing', function (): void {
    config()->set('aether-listings-management.production_host', 'other.example.test');
    $clinic = listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    fakeListingSyncGoogle([
        'accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west']],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west']],
    ]);

    expect(array_column(app(ListingSyncEntries::class)->items($clinic), 'storeCode'))->toBe(['west', 'jane_west']);

    $lock = Cache::lock(ListingSyncRunner::LOCK, 60);
    expect($lock->get())->toBeTrue();
    try {
        expect(app(ListingSyncRunner::class)->run('clinical_locations-west'))->toBeGreaterThan(time());
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }

    $runner = app(ListingSyncRunner::class);
    $runner->run('clinical_locations-west');

    $count = Http::recorded()->count();
    $runner->run('clinical_locations-west');
    expect(Http::recorded()->count())->toBeGreaterThan($count);
    Http::assertNotSent(static fn (Request $request): bool => in_array($request->method(), ['PATCH', 'DELETE'], true)
        || ($request->method() === 'POST' && str_contains($request->url(), '/locations')));
});

it('makes no Google request for an excluded clinic or a provider barred at that clinic', function (): void {
    listingSyncFixture('clinical_locations', 'west', [
        'google_business_profile_exclude_query' => true,
        'google_business_profile_exclude_providers_query' => true,
    ]);
    listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    Http::fake([]);

    $runner = app(ListingSyncRunner::class);
    expect($runner->run('clinical_locations-west'))->toBeNull()
        ->and($runner->run('people-jane'))->toBeNull();
    Http::assertNothingSent();
});

it('applies the site eligibility rule when the add-on builds provider listings', function (): void {
    $clinic = listingSyncFixture('clinical_locations', 'west');
    $fields = ['clinical_locations' => ['clinical_locations-west'], 'person_name' => listingSyncPersonName()];
    $eligible = listingSyncFixture('people', 'jane', ['clinical_role_query' => true] + $fields);
    $ineligible = listingSyncFixture('people', 'resident', ['clinical_role_query' => false] + $fields);

    $entries = app(ListingSyncEntries::class);
    expect($entries->items($ineligible))->toBe([])
        ->and(array_column($entries->items($eligible), 'storeCode'))->toBe(['jane_west'])
        ->and(array_column($entries->items($clinic), 'storeCode'))->toBe(['west', 'jane_west']);
});

it('sends the site closure merge to the add-on and respects a clinic opt-out', function (): void {
    $today = Date::parse(SpecialHours::today());
    $localDate = $today->copy()->addDays(3)->toDateString();
    $systemDate = $today->copy()->addDays(5)->toDateString();
    $local = ['type' => 'holiday', 'enabled' => true, 'rules' => [
        ['type' => 'rule', 'date' => $localDate, 'service_mode' => 'in_person', 'status' => 'open',
            'time_span' => [['type' => 'new_set', 'open' => '09:00', 'close' => '12:00']]],
    ]];
    $system = ['type' => 'holiday', 'enabled' => true, 'rules' => [
        ['type' => 'rule', 'date' => $localDate, 'service_mode' => 'in_person', 'status' => 'closed'],
        ['type' => 'rule', 'date' => $systemDate, 'service_mode' => 'in_person', 'status' => 'closed'],
    ]];

    $set = GlobalSet::make('uams_fad_settings');
    Assert::assertInstanceOf(StatamicGlobalSet::class, $set);
    $set->title('Find a Doc Settings');
    $set->sites(['default' => null]);
    $set->save();

    $variables = $set->makeLocalization('default');
    Assert::assertInstanceOf(Variables::class, $variables);
    $variables->data(['location_closures' => [$system]]);
    $variables->save();

    $hours = [
        'regular_hours' => [['type' => 'custom', 'days' => ['monday'], 'service_mode' => 'in_person', 'status' => 'open_24h']],
        'special_hours' => [$local],
    ];
    $clinic = listingSyncFixture('clinical_locations', 'west', $hours);
    $optedOut = listingSyncFixture('clinical_locations', 'east', $hours + ['system_closures' => 'suppress']);
    $expected = app(SystemLocationClosures::class)->effectiveSpecialHours([$local], null);
    $entries = app(ListingSyncEntries::class);
    $clinicHours = $entries->items($clinic)[0]->fields['specialHours'] ?? null;
    $localHours = SpecialHours::fromRows([$local], $today->toDateString());

    expect($clinicHours)->toBe(SpecialHours::fromRows($expected, $today->toDateString()))
        ->not->toBe($localHours)
        ->and($entries->items($optedOut)[0]->fields['specialHours'] ?? null)->toBe($localHours);
});

it('retries a rate-limited update without settling its inputs', function (): void {
    listingSyncFixture('clinical_locations', 'west');
    $groups = ['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old title']]];
    fakeListingSyncGoogle($groups, 429);
    $job = new SyncListingEntry('clinical_locations-west');

    expect(function () use ($job): void {
        $job->handle(app(ListingSyncRunner::class));
    })->toThrow(RateLimitedException::class)
        ->and($job->backoff())->toBe([30, 60, 120, 300, 600]);

    $job->handle(app(ListingSyncRunner::class));
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(2);
});

/** @return array{street: string, city: string, state: string, postal: string} */
function listingRetryAddress(): array
{
    return ['street' => '1 Main St', 'city' => 'Little Rock', 'state' => 'AR', 'postal' => '72201'];
}

function fakeListingRetryGoogle(Closure $listingRequest): void
{
    Http::fake(static fn (Request $request) => match (parse_url($request->url(), PHP_URL_PATH)) {
        '/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
        '/v1/accounts' => Http::response(['accounts' => [['name' => 'accounts/101', 'type' => 'LOCATION_GROUP']]]),
        '/v1/attributes' => Http::response(['attributeMetadata' => [
            ['valueType' => 'BOOL', 'parent' => 'attributes/has_wheelchair_accessible_entrance'],
        ]]),
        default => $listingRequest($request),
    });
}

it('does not create again while a partially configured listing is missing from Google inventory', function (): void {
    listingSyncFixture('clinical_locations', 'west', listingRetryAddress() + [
        'google_business_profile_has_wheelchair_accessible_entrance' => true,
    ]);
    $inventory = new class
    {
        public ?string $visibleName = null;

        /** @var array<array-key, mixed> */
        public array $created = [];
    };
    fakeListingRetryGoogle(static function (Request $request) use ($inventory) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/accounts/101/locations') {
            if ($request->method() === 'POST') {
                $inventory->created = $request->data() + ['name' => 'locations/9'];

                return Http::response(['name' => 'locations/9']);
            }

            return Http::response(['locations' => $inventory->visibleName === null ? [] : [['name' => $inventory->visibleName] + $inventory->created]]);
        }

        if ($path === '/v1/locations/9/attributes') {
            if ($request->method() === 'GET') {
                return Http::response(['attributes' => []]);
            }
            if ($inventory->visibleName === null) {
                return Http::response(['error' => ['message' => 'Per-minute limit']], 429);
            }

            return Http::response([]);
        }

        throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url());
    });

    $runner = app(ListingSyncRunner::class);
    $run = static fn (): ?int => $runner->run('clinical_locations-west');
    $isCreate = static fn (Request $request): bool => $request->method() === 'POST' && ($request->data()['storeCode'] ?? null) === 'west';
    $isAttributeUpdate = static fn (Request $request): bool => $request->method() === 'PATCH'
        && parse_url($request->url(), PHP_URL_PATH) === '/v1/locations/9/attributes';
    expect($run)->toThrow(RateLimitedException::class);
    expect($run)->toThrow(RateLimitedException::class);
    expect(Http::recorded($isCreate))->toHaveCount(1);

    $inventory->visibleName = 'locations/99';
    expect($run())->toBeNull();
    expect(Http::recorded($isAttributeUpdate))->toHaveCount(1);

    $inventory->visibleName = 'locations/9';
    expect($run())->toBeNull();
    expect(Http::recorded($isAttributeUpdate))->toHaveCount(2)
        ->and(Http::recorded($isCreate))->toHaveCount(1);
    $count = Http::recorded()->count();
    expect($run())->toBeNull();
    Http::assertSentCount($count);
});

it('repairs a partial update after an editor restores the previously settled title', function (): void {
    $entry = listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    $item = app(ListingSyncEntries::class)->items($entry)[0];
    $remote = $item->fields + ['name' => 'locations/9', 'storeCode' => 'west'];
    $previousTitle = $remote['title'];
    fakeListingRetryGoogle(static function (Request $request) use (&$remote) {
        return match ([parse_url($request->url(), PHP_URL_PATH), $request->method()]) {
            ['/v1/accounts/101/locations', 'GET'] => Http::response(['locations' => [$remote]]),
            ['/v1/locations/9/attributes', 'GET'] => Http::response(['attributes' => []]),
            ['/v1/locations/9', 'PATCH'] => Http::response($remote = array_replace($remote, $request->data())),
            ['/v1/locations/9/attributes', 'PATCH'] => Http::response(['error' => ['message' => 'Per-minute limit']], 429),
            default => throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url()),
        };
    });

    $runner = app(ListingSyncRunner::class);
    $run = static fn (): ?int => $runner->run('clinical_locations-west');
    expect($run())->toBeNull();
    $count = Http::recorded()->count();
    expect($run())->toBeNull();
    Http::assertSentCount($count);

    $entry->set('title', 'Changed clinic title');
    $entry->set('google_business_profile_has_wheelchair_accessible_entrance', true);
    $entry->saveQuietly();

    expect($run)->toThrow(RateLimitedException::class);
    expect($remote['title'])->toBe('Changed clinic title');

    $entry->set('title', $previousTitle);
    $entry->set('google_business_profile_has_wheelchair_accessible_entrance', null);
    $entry->saveQuietly();

    expect($run())->toBeNull();
    expect($remote['title'])->toBe($previousTitle);
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'
        && parse_url($request->url(), PHP_URL_PATH) === '/v1/locations/9'))->toHaveCount(2);
});

it('blocks a live provider write if the health site would change the public provider URL', function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'UAMS Health', 'url' => 'https://sync.example.test/health/', 'locale' => 'en_US'],
    ]);
    listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    Http::fake([]);

    expect(app(ListingSyncRunner::class)->run('people-jane'))->toBeNull();
    Http::assertNothingSent();
});
