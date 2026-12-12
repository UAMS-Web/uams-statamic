<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Facades\User;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaObjectReplicatorDataController;
use UAMSWeb\Aether\Schema\Templates\SchemaPropertyValidator;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;

uses(StacheIsolatedTestCase::class);

covers(SchemaObjectReplicatorDataController::class);

/**
 * `SchemaObjectReplicatorDataController` answers the schema_object fieldtype with the
 * replicator config and meta for each property of the selected schema types
 * (UAMS-Web/uams-statamic#848).
 *
 * The acting user is never saved, so nothing is written to the `users` submodule.
 *
 * Mutation: 100% on UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaObjectReplicatorDataController (28 mutants), measured on macOS on 2026-11-25
 * without --covered-only.
 *
 * @command  php artisan test --compact tests/Feature/Http/Controllers/CP/SchemaObjectReplicatorDataControllerTest.php
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    config(['schema_object.property_blacklist' => []]);

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('replicator-data-user');
    $user->email('replicator-data@example.test');
    $user->makeSuper();

    actingAs($user);
});

/**
 * The decoded answer to a request with the given input.
 *
 * @param  array<mixed>  $input
 * @return array<mixed>
 */
function replicatorDataFor(array $input): array
{
    $response = postJson(mustBeString(cp_route('schema-object.replicator-data'), 'the replicator data route'), $input);
    $response->assertOk();

    return mustBeArray($response->json(), 'the answer');
}

/**
 * The property names the answer lists for a request with the given input.
 *
 * @param  array<mixed>  $input
 */
function replicatorPropertyNames(array $input): mixed
{
    return replicatorDataFor($input)['property_names'] ?? null;
}

/**
 * A value as it reads after a trip through JSON.
 */
function replicatorDataJson(mixed $value): mixed
{
    return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
}

it('lists each type\'s properties in turn, each property once', function (): void {
    $thing = SchemaPropertyValidator::validPropertiesForType('Thing');
    $rating = SchemaPropertyValidator::validPropertiesForType('Rating');

    expect(array_diff($rating, $thing))->not->toBe([])
        ->and(replicatorPropertyNames(['types' => ['Thing', 'Rating']]))->toBe([...$thing, ...array_values(array_diff($rating, $thing))])
        ->and(replicatorPropertyNames(['types' => ['Rating', 'Thing']]))->toBe($rating);
});

it('hides a type\'s own properties when there is no general list', function (): void {
    config(['schema_object.property_blacklist' => ['specific' => ['Thing' => ['name']]]]);

    expect(replicatorPropertyNames(['types' => ['Thing']]))
        ->toBe(array_values(array_diff(SchemaPropertyValidator::validPropertiesForType('Thing'), ['name'])));
});
