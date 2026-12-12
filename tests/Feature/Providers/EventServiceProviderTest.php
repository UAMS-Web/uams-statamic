<?php

declare(strict_types=1);

use App\Listeners\AppendOrphanBanner;
use App\Listeners\AppendPublishDependencyBanner;
use App\Listeners\CaptureRedirectOnEntryDelete;
use App\Listeners\DeleteYamlAssetMetadata;
use App\Listeners\DisambiguateEntryTitle;
use App\Listeners\DispatchLocationRegionBackfill;
use App\Listeners\ForgetSiteTree;
use App\Listeners\HashVisibilityPassword;
use App\Listeners\PreserveGoogleBusinessProfileCategoryGcid;
use App\Listeners\PreventDeletingMounts;
use App\Listeners\PreventMountingToTreeRoot;
use App\Listeners\RedirectOrphanedDescendants;
use App\Listeners\RedirectSuppressedDependents;
use App\Listeners\ScanLinksOnPublish;
use App\Listeners\SetAssetMetadataFromUpload;
use App\Listeners\SetCurrentEntryForTitleFormat;
use App\Listeners\SyncEntryPublishedStatus;
use App\Listeners\ValidateClinicalExpertiseEntry;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use Illuminate\Support\Facades\Event;
use Statamic\Events\AssetDeleting;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;
use Statamic\Events\CollectionSaving;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntryDeleting;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Events\FormSubmitted;
use Statamic\Events\GlobalSetDeleted;
use Statamic\Events\GlobalSetSaved;
use Statamic\Events\GlobalVariablesDeleted;
use Statamic\Events\GlobalVariablesSaved;
use Statamic\Events\ResponseCreated;
use Statamic\Events\StacheCleared;
use Statamic\Events\StacheWarmed;
use Statamic\Events\TermSaved;
use Statamic\Events\TermSaving;
use Tests\TestCase;
use UAMSWeb\Aether\Fieldtypes\Listeners\EnforceChoiceSubmissionLimits;
use UAMSWeb\Aether\Schema\Listeners\InvalidateSchemaJsonLdCache;

/**
 * Every listener in `app/Listeners` is registered once, through
 * `EventServiceProvider::listens()`, for exactly the events its `handle*()` methods
 * take (UAMS-Web/uams-statamic-archive#3225, UAMS-Web/uams-statamic-archive#3240).
 *
 * The expected pairs are read from each listener's signatures, which is the rule
 * Laravel's listener discovery applied. With discovery on as well as `listens()`,
 * every listed pair was registered twice; a listener left out of `listens()` with
 * discovery off is registered for nothing. Both fail here.
 *
 * @command  php artisan test --compact tests/Feature/Providers/EventServiceProviderTest.php
 */
uses(TestCase::class);

covers(App\Providers\EventServiceProvider::class);

/**
 * The (event, listener method) pairs each listener's `handle*()` methods take.
 *
 * @return list<string> Pairs written `Event => Listener@method`, sorted
 */
function eventServiceProviderExpectedPairs(): array
{
    $pairs = [];

    // Read every class file under app/Listeners
    foreach (glob(app_path('Listeners/*.php')) ?: [] as $file) {
        $class = 'App\\Listeners\\'.basename($file, '.php');

        // A file under app/Listeners that declares no class of its name is a defect
        if (! class_exists($class)) {
            throw new RuntimeException($file.' does not declare '.$class);
        }

        $reflection = new ReflectionClass($class);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            // Take the methods discovery treated as handlers
            if (! str_starts_with($method->getName(), 'handle') || $method->getDeclaringClass()->getName() !== $class) {
                continue;
            }

            $type = ($method->getParameters()[0] ?? null)?->getType();
            $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

            // Pair the method with each event class its first parameter accepts
            foreach ($types as $named) {
                if ($named instanceof ReflectionNamedType && ! $named->isBuiltin()) {
                    $pairs[] = $named->getName().' => '.$class.'@'.$method->getName();
                }
            }
        }
    }

    sort($pairs);

    return $pairs;
}

/**
 * The (event, listener method) pairs the dispatcher holds for `App\Listeners`.
 *
 * A listener registered by class name alone runs its `handle()` method.
 *
 * @return list<string> Pairs written `Event => Listener@method`, sorted, with
 *                      a pair registered twice listed twice
 */
function eventServiceProviderRegisteredPairs(): array
{
    $pairs = [];

    foreach (Event::getRawListeners() as $event => $listeners) {
        foreach (mustBeArray($listeners, 'the '.$event.' listeners') as $listener) {
            // Keep the app's own listeners, named by class
            if (! is_string($listener) || ! str_starts_with($listener, 'App\\Listeners\\')) {
                continue;
            }

            $pairs[] = $event.' => '.(str_contains($listener, '@') ? $listener : $listener.'@handle');
        }
    }

    sort($pairs);

    return $pairs;
}

it('registers each listener in app/Listeners once for each event it handles', function (): void {
    $expected = eventServiceProviderExpectedPairs();

    // A listener file the reader found nothing in would make this pass vacuously
    expect(count($expected))->toBeGreaterThanOrEqual(count(glob(app_path('Listeners/*.php')) ?: []));

    expect(eventServiceProviderRegisteredPairs())->toBe($expected);
});

it('keeps listener discovery off', function (): void {
    // Discovery registers the same pairs a second time, after `listens()`
    expect(new EventServiceProvider(app())->shouldDiscoverEvents())->toBeFalse();
});

it('maps each event to its listeners in the order they run', function (): void {
    // Each entry is written out so that dropping one, the listener another package also
    // registers included, fails here: the pair check above reads only `App\Listeners`
    expect(new App\Providers\EventServiceProvider(app())->listens())->toBe([
        EntrySaving::class => [
            SetCurrentEntryForTitleFormat::class,
            ValidateClinicalExpertiseEntry::class,
            SyncEntryPublishedStatus::class,
            HashVisibilityPassword::class,
        ],
        CollectionSaving::class => [
            PreventMountingToTreeRoot::class,
        ],
        EntryBlueprintFound::class => [
            AppendOrphanBanner::class,
            AppendPublishDependencyBanner::class,
        ],
        ResponseCreated::class => [
            RedirectOrphanedDescendants::class,
            RedirectSuppressedDependents::class,
        ],
        AssetDeleting::class => [
            DeleteYamlAssetMetadata::class,
        ],
        AssetUploaded::class => [
            SetAssetMetadataFromUpload::class,
        ],
        AssetReuploaded::class => [
            SetAssetMetadataFromUpload::class,
        ],
        EntrySaved::class => [
            ScanLinksOnPublish::class,
            DisambiguateEntryTitle::class,
            SetCurrentEntryForTitleFormat::class,
            DispatchLocationRegionBackfill::class,
        ],
        EntryDeleted::class => [
            CaptureRedirectOnEntryDelete::class,
        ],
        EntryDeleting::class => [
            PreventDeletingMounts::class,
        ],
        GlobalSetSaved::class => [
            ForgetSiteTree::class,
        ],
        GlobalSetDeleted::class => [
            ForgetSiteTree::class,
        ],
        GlobalVariablesSaved::class => [
            ForgetSiteTree::class,
        ],
        GlobalVariablesDeleted::class => [
            ForgetSiteTree::class,
        ],
        StacheCleared::class => [
            ForgetSiteTree::class,
        ],
        StacheWarmed::class => [
            ForgetSiteTree::class,
        ],
        TermSaving::class => [
            PreserveGoogleBusinessProfileCategoryGcid::class,
        ],
    ]);
});

it('registers the app listeners with the dispatcher in the order listens() gives', function (): void {
    $map = new App\Providers\EventServiceProvider(app())->listens();

    // A map read as empty would make this pass vacuously
    expect($map)->not->toBeEmpty();

    foreach ($map as $event => $listeners) {
        $own = array_values(array_filter($listeners, fn (string $listener): bool => str_starts_with($listener, 'App\\Listeners\\')));
        $registered = array_values(array_filter(
            mustBeArray(Event::getRawListeners()[$event] ?? [], 'the '.$event.' listeners'),
            fn (mixed $listener): bool => is_string($listener) && str_starts_with($listener, 'App\\Listeners\\'),
        ));

        expect($registered)->toBe($own);
    }
});

it('registers the choice submission limits listener for FormSubmitted exactly once', function (): void {
    // `aether-fieldtypes` registers it; a second registration here ran it twice on every submission (#1972)
    expect(new App\Providers\EventServiceProvider(app())->listens())->not->toHaveKey(FormSubmitted::class);

    $registered = array_values(array_filter(
        mustBeArray(Event::getRawListeners()[FormSubmitted::class] ?? [], 'the FormSubmitted listeners'),
        fn (mixed $listener): bool => is_string($listener) && strtok($listener, '@') === EnforceChoiceSubmissionLimits::class,
    ));

    expect($registered)->toBe([EnforceChoiceSubmissionLimits::class]);
});

it('registers one cache invalidation listener for each schema content event', function (): void {
    $events = [EntrySaved::class, GlobalSetSaved::class, GlobalVariablesSaved::class, TermSaved::class];

    foreach ($events as $event) {
        $listeners = mustBeArray(Event::getRawListeners()[$event] ?? [], 'the '.$event.' listeners');
        $registered = array_filter(
            $listeners,
            fn (mixed $listener): bool => is_string($listener) && strtok($listener, '@') === InvalidateSchemaJsonLdCache::class,
        );

        expect($registered)->toHaveCount(1);
    }
});
