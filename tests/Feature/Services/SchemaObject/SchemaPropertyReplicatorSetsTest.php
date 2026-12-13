<?php

declare(strict_types=1);

use Statamic\Facades\Scope;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaPropertyReplicatorSets;

uses(TestCase::class);

// cspell:ignore actionstatustype

/**
 * The Antlers set every range type list ends with.
 *
 * @return array<int|string, mixed>
 */
function replicatorAntlersSet(): array
{
    return [
        ['handle' => 'antlers'],
        'display' => 'Antlers',
        'icon' => 'fieldtype-code',
        'fields' => [
            [
                'handle' => 'value',
                'field' => [
                    'type' => 'code',
                    'display' => 'Antlers',
                    'mode' => 'html',
                    'mode_selectable' => false,
                ],
            ],
        ],
    ];
}

/**
 * The set handles setsForRangeTypes() builds for the given range types, in order.
 *
 * @param  list<string>  $types
 * @return list<int|string>
 */
function schemaReplicatorSetHandles(SchemaPropertyReplicatorSets $service, array $types): array
{
    $sets = data_get($service->setsForRangeTypes($types), 'main.sets');

    return \is_array($sets) ? array_keys($sets) : [];
}

/**
 * The replicator set config SchemaPropertyReplicatorSets builds from Schema.org range
 * types, the set meta and defaults it builds ahead for the Vue replicator, and the flattened
 * set list the Vue component reads.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaObject/SchemaPropertyReplicatorSetsTest.php
 */
it('keys meta by a set\'s own handle, and skips sets without usable fields', function (): void {
    $meta = (new SchemaPropertyReplicatorSets)->metaForSets(['main' => ['sets' => [
        'listed' => ['handle' => 'own', 'fields' => [['handle' => 'value', 'field' => ['type' => 'text']]]],
        'not a set' => 'text',
        'fields not a list' => ['fields' => 'text'],
        'no fields' => ['fields' => []],
        'an object handle' => ['handle' => ['x'], 'fields' => [['handle' => 'value', 'field' => ['type' => 'text']]]],
    ]]]);

    expect(array_keys($meta['new']))->toBe(['own', 'an object handle'])
        ->and($meta['defaults'])->toBe(['own' => ['value' => null], 'an object handle' => ['value' => null]]);
});

it('flattens each set\'s fields for the Vue replicator', function (): void {
    $service = new SchemaPropertyReplicatorSets;

    expect($service->configSetsForVue($service->setsForRangeTypes(['Number'])))->toBe([
        [
            'display' => 'Main',
            'sets' => [
                [
                    'handle' => 'number',
                    ['handle' => 'number'],
                    'display' => 'Number',
                    'icon' => 'fieldtype-float',
                    'fields' => [
                        ['handle' => 'value', 'type' => 'float', 'display' => 'Number'],
                    ],
                ],
                [
                    'handle' => 'antlers',
                    ['handle' => 'antlers'],
                    'display' => 'Antlers',
                    'icon' => 'fieldtype-code',
                    'fields' => [
                        ['handle' => 'value', 'type' => 'code', 'display' => 'Antlers', 'mode' => 'html', 'mode_selectable' => false],
                    ],
                ],
            ],
        ],
    ]);
});

it('names a scope the site registers for the entry picker of a multi-word type', function (): void {
    $sets = data_get((new SchemaPropertyReplicatorSets)->setsForRangeTypes(['MedicalOrganization']), 'main.sets');
    $picker = collect(\is_array($sets) ? $sets : [])
        ->map(static fn (mixed $set): mixed => data_get($set, 'fields.0.field'))
        ->first(static fn (mixed $field): bool => data_get($field, 'type') === 'entries');

    // Statamic drops a scope handle it cannot find, which leaves the picker listing every entry
    expect(data_get($picker, 'query_scopes'))->toBe(['entries_by_schema_type_medical_organization'])
        ->and(Scope::find('entries_by_schema_type_medical_organization'))->not->toBeNull();
});

it('replaces a set\'s own numbered handle entry with the resolved one, and keeps its other entries', function (): void {
    expect((new SchemaPropertyReplicatorSets)->configSetsForVue(['main' => ['display' => 'Main', 'sets' => [
        'listed' => [['handle' => 'stale'], ['handle' => 'kept', 'extra' => true], 'display' => 'Listed', 'note' => ['handle' => 'named']],
    ]]]))->toBe([
        [
            'display' => 'Main',
            'sets' => [
                [
                    'handle' => 'listed',
                    ['handle' => 'listed'],
                    ['handle' => 'kept', 'extra' => true],
                    'display' => 'Listed',
                    'note' => ['handle' => 'named'],
                    'fields' => [],
                ],
            ],
        ],
    ]);
});
