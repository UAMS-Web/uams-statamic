<?php

declare(strict_types=1);

namespace App\Providers;

use App\Entries\EntryRepository;
use App\Http\Controllers\CP\Collections\LocalizeEntryController;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Entries\EntryRepository as EntryRepositoryContract;
use Statamic\Entries\Entry as BaseEntry;
use Statamic\Http\Controllers\CP\Collections\LocalizeEntryController as StatamicLocalizeEntryController;
use Statamic\Statamic;
use UAMSWeb\Aether\Shared\Entries\EntryClassRegistry;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: BooleanAndToBooleanOr, CoalesceRemoveLeft, IfNegated, NotIdenticalToIdentical, RemoveArrayItem, RemoveMethodCall, TernaryNegated, TrueToFalse
/**
 * Service provider for registering custom entry repository, entry class bindings,
 * and controller overrides.
 *
 * This provider customizes Statamic's behavior by:
 *   - Registering a custom `EntryRepository` to override the default Statamic
 *     entry repository.
 *   - Re-binding the `Entry` contract to dynamically instantiate the class a
 *     collection registers on `aether-shared`'s `EntryClassRegistry` (#1653), or
 *     the default `Statamic\Entries\Entry` otherwise.
 *   - Overriding the default `LocalizeEntryController` with a custom
 *     implementation that enhances error handling with toast notifications.
 */
class CustomEntryServiceProvider extends ServiceProvider
{
    /**
     * Register services and bindings in the application container.
     *
     * This method performs the following registrations:
     *   - Binds the custom `EntryRepository` to the `EntryRepositoryContract`
     *     interface using Statamic's repository helper, ensuring all entry-related
     *     operations use the custom repository.
     *   - Overrides the default `LocalizeEntryController` with a custom
     *     implementation to improve error handling and user feedback.
     */
    #[\Override]
    public function register(): void
    {
        // ---
        // Bind the custom EntryRepository to the EntryRepositoryContract interface. This
        // ensures Statamic uses our custom repository for all entry operations.
        // ---
        Statamic::repository(
            EntryRepositoryContract::class,
            EntryRepository::class
        );

        // ---
        // Override the default Statamic LocalizeEntryController with our custom version.
        // The custom controller enhances error handling by providing toast notifications.
        // ---
        $this->app->bind(
            StatamicLocalizeEntryController::class,
            LocalizeEntryController::class
        );

        // ---
        // Statamic whitelists its own Entry class for cache unserialization, but
        // PHP's allowed_classes does not cover subclasses. Without this, Stache
        // returns __PHP_Incomplete_Class for any cached entry of a class a
        // collection registers (PersonEntry, KnowledgeBaseEntry). Add-on providers
        // register ahead of this one, so their registrations are already present.
        // ---
        $registry = $this->app->make(EntryClassRegistry::class);

        // Get the existing cache.serializable_classes configuration
        /** @var Repository $config */
        $config = $this->app->make('config');
        $existing = $config->get('cache.serializable_classes');

        // Check if the cache.serializable_classes configuration is set and is not true
        if (
            $existing !== null
            && $existing !== true
        ) {
            // ---
            // Merge the existing configuration with the registered entry classes. If
            // the existing configuration is not an array, convert it to an array.
            // ---
            $config->set('cache.serializable_classes', [
                ...(\is_array($existing) ? $existing : []),
                ...$registry->classes(),
            ]);
        }
    }

    /**
     * Bootstrap application services.
     *
     * This method re-binds the `EntryContract` to dynamically instantiate the
     * appropriate entry class based on the collection handle: for a collection that
     * registers an entry class on `EntryClassRegistry`, that class;
     * otherwise, the default `BaseEntry`.
     */
    public function boot(): void
    {
        // Dynamically bind the EntryContract to instantiate the appropriate entry class.
        $this->app->bind(
            function (Container $app, array $parameters): EntryContract {
                // ---
                // Extract the collection handle from the parameters, defaulting to null if not
                // provided.
                // ---
                /** @var array<string, mixed> $parameters */
                $collectionHandle = $parameters['collectionHandle'] ?? null;

                // A collection that registers its own entry class on the shared registry
                $class = $app->make(EntryClassRegistry::class)->classFor(\is_string($collectionHandle) ? $collectionHandle : null);

                if ($class !== null) {
                    // Return an instance of the registered class
                    return new $class;
                }

                // Otherwise, return the default Statamic Entry instance.
                return new BaseEntry;
            }
        );
    }
}
