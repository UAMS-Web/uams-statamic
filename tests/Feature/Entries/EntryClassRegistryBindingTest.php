<?php

declare(strict_types=1);

use App\Providers\CustomEntryServiceProvider;
use App\Providers\PeopleCollectionServiceProvider;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Entries\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\People\Entries\PersonEntry;
use UAMSWeb\Aether\People\ServiceProvider as PeopleServiceProvider;
use UAMSWeb\Aether\Shared\Entries\EntryClassRegistry;
use UAMSWebAetherKnowledgeBase\Entries\KnowledgeBaseEntry;

uses(TestCase::class);

covers(CustomEntryServiceProvider::class, PeopleCollectionServiceProvider::class);

/**
 * The site builds each collection's entries as the class registered on `aether-shared`'s
 * `EntryClassRegistry` (#1653), in place of the registry it kept in `CollectionExtensions`.
 *
 * `aether-knowledge-base` registers `KnowledgeBaseEntry` and `aether-people` registers
 * `PersonEntry`, each from its own provider; the site registers neither (#1767). A collection registered here as `widgets` stands in for one an
 * add-on adds. The entries store's re-wrap from the registry is covered in
 * `tests/Feature/Stache/CollectionEntriesStoreTest.php`.
 *
 * @command  php artisan test --compact tests/Feature/Entries/EntryClassRegistryBindingTest.php
 */
it('resolves one registry for the whole application', function (): void {
    expect(app(EntryClassRegistry::class))->toBe(app(EntryClassRegistry::class));
});

it('registers the people and knowledge base entry classes', function (): void {
    $registry = app(EntryClassRegistry::class);

    expect($registry->classFor('people'))->toBe(PersonEntry::class)
        ->and($registry->classFor('knowledge_bases'))->toBe(KnowledgeBaseEntry::class)
        ->and($registry->classFor('pages'))->toBeNull()
        ->and($registry->classes())->toEqualCanonicalizing([PersonEntry::class, KnowledgeBaseEntry::class]);
});

it('registers people under the configured collection handle, from the add-on', function (): void {
    $registry = new EntryClassRegistry;
    app()->instance(EntryClassRegistry::class, $registry);
    config()->set('people.collection', 'staff');

    new PeopleServiceProvider(app())->register();

    expect($registry->classFor('staff'))->toBe(PersonEntry::class)
        ->and($registry->classFor('people'))->toBeNull();
});

it('leaves the people entry class to the add-on, registering none from the site', function (): void {
    $registry = new EntryClassRegistry;
    app()->instance(EntryClassRegistry::class, $registry);

    new PeopleCollectionServiceProvider(app())->register();

    expect($registry->classes())->toBe([]);
});

it('lets the cache unserialize every registered entry class', function (): void {
    expect(config('cache.serializable_classes'))->toContain(PersonEntry::class, KnowledgeBaseEntry::class);
})->skip(
    fn (): bool => ! \is_array(config('cache.serializable_classes')),
    'cache.serializable_classes allows every class here, so there is no list to extend',
);

it("builds a registered collection's entries as its class, and any other collection's as the stock entry", function (): void {
    app(EntryClassRegistry::class)->register('widgets', PersonEntry::class);

    expect(app(EntryContract::class, ['collectionHandle' => 'widgets']))->toBeInstanceOf(PersonEntry::class)
        ->and(app(EntryContract::class, ['collectionHandle' => 'people']))->toBeInstanceOf(PersonEntry::class)
        ->and(app(EntryContract::class, ['collectionHandle' => 'knowledge_bases']))->toBeInstanceOf(KnowledgeBaseEntry::class)
        ->and(app(EntryContract::class, ['collectionHandle' => 'pages'])::class)->toBe(Entry::class)
        ->and(app(EntryContract::class)::class)->toBe(Entry::class);
});

it('adds the registered entry classes to an allow list of serializable cache classes (#870)', function (): void {
    config(['cache.serializable_classes' => ['App\\Listed']]);

    new CustomEntryServiceProvider(app())->register();

    expect(config('cache.serializable_classes'))->toBe(['App\\Listed', ...app(EntryClassRegistry::class)->classes()]);
});

it('allows only the registered entry classes when the cache allows no class (#870)', function (): void {
    config(['cache.serializable_classes' => false]);

    new CustomEntryServiceProvider(app())->register();

    expect(config('cache.serializable_classes'))->toBe(app(EntryClassRegistry::class)->classes());
});

it('leaves the serializable cache classes alone when every class or no setting applies (#870)', function (?bool $existing): void {
    config(['cache.serializable_classes' => $existing]);

    new CustomEntryServiceProvider(app())->register();

    expect(config('cache.serializable_classes'))->toBe($existing);
})->with([
    'true, which allows every class' => [true],
    'not set' => [null],
]);
