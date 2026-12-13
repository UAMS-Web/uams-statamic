<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Coverage for the two identity-keyed memo keys in {@see SchemaOutputService} (UAMS-Web/uams-statamic-archive#1967).
 *
 * Both fell back to `spl_object_hash()` when an entity exposed no id. That hash is
 * a memory address: free an object and the next allocation is handed the same one,
 * so two unrelated id-less entities computed the SAME memo key and the second was
 * served the first's context bag or terms-augment payload. UAMS-Web/uams-statamic-archive#1909 fixed the identical
 * defect one layer over, in the persisted output cache, and named these as residue.
 *
 * The fix here could NOT be UAMS-Web/uams-statamic-archive#1909's — that one declines to cache, which costs a
 * recompose. These memos exist precisely to avoid that recompose on a path measured
 * at 12.5s versus 1.6s (UAMS-Web/uams-statamic-archive#1842). So they pin the object instead, which makes the
 * collision impossible by construction rather than merely detectable.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaOutputServiceMemoIdentityTest.php
 */
uses(TestCase::class);

/**
 * Call one of the private key builders.
 */
function schemaMemoKeyFor(string $method, object $subject): string
{
    $service = app(SchemaOutputService::class);

    $key = (new ReflectionMethod(SchemaOutputService::class, $method))->invoke($service, $subject);

    Assert::assertIsString($key);

    return $key;
}

/**
 * A freshly made entry, narrowed to the concrete model.
 *
 * Real objects rather than Mockery doubles throughout this file: Mockery retains
 * every mock until `Mockery::close()`, so `unset()` never frees one and the id is
 * never recycled — which would make every collision test here pass vacuously.
 */
function schemaMemoFixtureEntry(): EntryModel
{
    $entry = Entry::make();
    Assert::assertInstanceOf(EntryModel::class, $entry);

    return $entry;
}

it('does not hand a second id-less entity the first one\'s context memo key', function (): void {
    $first = schemaMemoFixtureEntry();
    $firstKey = schemaMemoKeyFor('antlersEntityContextCacheKey', $first);

    // Drop the only local reference. The pin inside the service is now the sole
    // thing keeping this object alive — which is exactly what stops its id being
    // reissued to the next allocation.
    unset($first);

    $second = schemaMemoFixtureEntry();
    $secondKey = schemaMemoKeyFor('antlersEntityContextCacheKey', $second);

    expect($secondKey)->not->toBe($firstKey);
});

it('does not hand a second id-less parent the first one\'s terms-augment memo key', function (): void {
    $first = schemaMemoFixtureEntry();
    $firstKey = schemaMemoKeyFor('memoKeyForTermsAugmentParent', $first);

    unset($first);

    $second = schemaMemoFixtureEntry();
    $secondKey = schemaMemoKeyFor('memoKeyForTermsAugmentParent', $second);

    expect($secondKey)->not->toBe($firstKey);
});
