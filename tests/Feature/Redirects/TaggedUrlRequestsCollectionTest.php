<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Collection as IlluminateCollection;
use Inertia\Testing\AssertableInertia;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Tests\Support\EntriesAndTermsIsolatedTestCase;
use UAMSWeb\Aether\Redirects\Services\TaggedUrlRequestStore;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlRequest;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

/**
 * The `tagged_url_requests` collection that `uams-web/aether-redirects` saves a
 * request for a tagged URL alone into (#2122). The add-on offers the tagged URL
 * choice on the Request a redirect form only when the collection exists, and it
 * serves no blueprint for it, so the collection is defined in `content/` and its
 * blueprint is a byte-identical copy of the add-on's reference
 * `docs/blueprints/tagged_url_request.yaml`.
 *
 * Saving runs on {@see EntriesAndTermsIsolatedTestCase}, so the request lands in
 * this process's copy of `collections/` and never in the shared content mirror.
 *
 * @command  php artisan test --compact tests/Feature/Redirects/TaggedUrlRequestsCollectionTest.php
 */
uses(EntriesAndTermsIsolatedTestCase::class);

/**
 * The request collection, failing the test when it is not defined.
 */
function taggedRequestsCollection(): StatamicCollection
{
    return mustBe(StatamicCollection::class, Collection::findByHandle(TaggedUrlRequestStore::COLLECTION), 'the tagged_url_requests collection');
}

/**
 * The request collection's only entry blueprint, failing the test when it has
 * none or more than one.
 */
function taggedRequestsBlueprint(): Blueprint
{
    expect(BlueprintFacade::in('collections/'.TaggedUrlRequestStore::COLLECTION))->toHaveCount(1);

    return mustBe(Blueprint::class, taggedRequestsCollection()->entryBlueprint(), 'the tagged_url_requests entry blueprint');
}

/**
 * The field handles of the request blueprint, in order.
 *
 * @return list<string>
 */
function taggedRequestsFieldHandles(): array
{
    $fields = mustBe(IlluminateCollection::class, taggedRequestsBlueprint()->fields()->all(), 'the blueprint fields');

    return array_values(array_map(strval(...), $fields->keys()->all()));
}

it('defines the request collection on the default site only, with no route', function (): void {
    $collection = taggedRequestsCollection();

    expect(array_values(mustBe(IlluminateCollection::class, $collection->sites(), 'the sites')->all()))->toBe(['default'])
        ->and($collection->route('default'))->toBeNull()
        ->and(TaggedUrlRequestStore::available())->toBeTrue();
})->coversNothing();

it('gives a request the fields of the add-on reference blueprint', function (): void {
    // Statamic puts `title` first in an entry blueprint that does not declare it, and adds no
    // `slug`, because the collection turns slugs off.
    expect(taggedRequestsFieldHandles())->toBe([
        'title', 'destination', 'utm_campaign', 'utm_id', 'utm_marketing_tactic', 'suppress_utm',
        'creative_services', 'job_number', 'requester', 'notes',
        'channel', 'steps', 'lists', 'custom_values', 'request_fields',
        'status', 'tagged_url', 'submitted_by', 'reviewed_by', 'rejection_reason',
    ]);
})->coversNothing();

it('offers the tagged URL choice on the Request a redirect form', function (): void {
    withoutMiddleware(PreventRequestForgery::class);

    // The CP layout loads the CP bundle, which is not built for this job.
    withoutVite();

    // Unsaved, so nothing is written to the users store; the id keys the permission cache.
    $user = mustBe(FileStatamicUser::class, User::make(), 'a new user');
    $user->id('tagged-url-requests-collection-super');
    $user->email('sulu@enterprise.test');
    $user->makeSuper();
    actingAs($user);

    /** @var string $url */
    $url = cp_route('marketing-redirects.create');

    get($url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('taggedAvailable', true));
})->coversNothing();

it('saves a submitted tagged URL request as a pending entry of the collection', function (): void {
    $store = app(TaggedUrlRequestStore::class);

    $row = $store->create(
        new TaggedUrlRequest('https://www.uams.edu/clinics/flu', fields: ['utm_campaign' => 'flu-2026']),
        'Hikaru Sulu',
        'Fall flu clinic mailer',
        'tagged-url-requests-collection-super',
        false,
        null,
    );

    $id = mustBeString($row['id'] ?? null, 'the saved entry id');
    $entry = mustBe(StatamicEntry::class, Entry::find($id), 'the saved entry');

    expect($entry->collectionHandle())->toBe(TaggedUrlRequestStore::COLLECTION)
        ->and($entry->get('destination'))->toBe('https://www.uams.edu/clinics/flu')
        ->and($entry->get('requester'))->toBe('Hikaru Sulu')
        ->and($entry->get('status'))->toBe('pending')
        ->and($store->pending())->toHaveCount(1);
})->coversNothing();
