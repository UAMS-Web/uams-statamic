<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Data;
use Statamic\Structures\Page;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaOutputService::class);

/**
 * Pins the lookups and identities of {@see SchemaOutputService}: `resolveEntity()`,
 * which finds the page's entry or term from the route's `data` parameter or the
 * request URL (a structure page resolving to its entry); `normalizeEntryId()`,
 * which reads a stored slot value as an entry id; `templateInstanceRowIdentity()`,
 * which names the replicator row that asks for a template instance; and
 * `resolveEffectiveTemplateInstanceIndexForWatermark()`, which issues the index.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaOutputServiceEntityResolutionTest.php
 */

/**
 * Call a non-public method of the service.
 */
function sosEntityCall(string $method, mixed ...$args): mixed
{
    return (new ReflectionMethod(SchemaOutputService::class, $method))->invoke(app(SchemaOutputService::class), ...$args);
}

/**
 * Route the request with the given `data` parameter, or with no route at all.
 */
function sosEntityRoute(bool $routed, object|string|null $data = null): void
{
    if (! $routed) {
        request()->setRouteResolver(fn (): ?Route => null);

        return;
    }

    $route = new Route('GET', '/page', []);
    $route->bind(request());
    $route->setParameter('data', $data);
    request()->setRouteResolver(fn (): Route => $route);
}

/**
 * An entry double with the given id.
 */
function sosEntityEntry(string $id = 'entry-1'): EntryModel&MockInterface
{
    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn($id);

    return $entry;
}

/**
 * Resolve the effective template instance index for one emit of `tpl-1` under `entry-1`.
 *
 * @param  array<string, mixed>  $context
 */
function sosEntityIndex(array $context, ?SchemaTemplateInstanceWatermarkBag $bag, bool $commit = true): mixed
{
    return sosEntityCall('resolveEffectiveTemplateInstanceIndexForWatermark', 'tpl-1', sosEntityEntry('entry-1'), ['s1'], $context, $bag, $commit);
}

/**
 * The watermark allocation key for `tpl-1` under `entry-1`.
 */
function sosEntityIndexKey(): string
{
    return mustBeString(sosEntityCall('templateInstanceWatermarkAllocationKey', 'tpl-1', ['s1'], sosEntityEntry('entry-1')), 'the allocation key');
}

it('reissues the index a replicator row already holds, and commits a new row\'s index for it', function (): void {
    $bag = new SchemaTemplateInstanceWatermarkBag;
    $row = fn (string $id, bool $commit = true): mixed => sosEntityIndex([SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX => 0, 'id' => $id], $bag, $commit);

    expect([$row('row-1'), $row('row-2', false), $row('row-1'), $row('row-2')])->toBe([0, 1, 0, 1])
        ->and($bag->issuedByRowIdentity)->toBe([sosEntityIndexKey() => ["entry-1\0"."0\0".'row-1' => 0, "entry-1\0"."0\0".'row-2' => 1]]);
});
