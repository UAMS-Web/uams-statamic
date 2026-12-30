<?php

declare(strict_types=1);

use App\Services\Identifiers\IdentifierAuditSurface;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use UAMSWeb\Aether\Clinical\ServiceProvider as AetherClinicalServiceProvider;
use UAMSWeb\Aether\People\Support\PeopleCollection;

/**
 * How the identifier audit surface reads rules out of a blueprint and parses each one (#900).
 *
 * Blueprints are written to a directory of the test's own; the rule parser is private and is
 * called by reflection with one rule string at a time.
 *
 * @command  php artisan test --compact tests/Feature/Services/Identifiers/IdentifierAuditSurfaceTest.php
 */
uses(TestCase::class);

covers(IdentifierAuditSurface::class);

beforeEach(function (): void {
    $this->auditSurfaceRoot = storage_path('framework/testing/identifier-audit-'.uniqid('', true));
    File::ensureDirectoryExists($this->auditSurfaceRoot);
});

afterEach(function (): void {
    File::deleteDirectory($this->auditSurfaceRoot);
});

/**
 * Write a blueprint document and return its path.
 */
function auditSurfaceBlueprint(string $root, string $yaml): string
{
    $path = $root.'/blueprint-'.uniqid('', true).'.yaml';
    File::put($path, $yaml);

    return $path;
}

/**
 * Parse one rule string as if it were found in the given collection's blueprint.
 *
 * @return array{collection: string, paths: list<string>, rowKey: string|null, label: string}|null
 */
function auditSurfaceParse(string $rule, string $collection = 'file_collection'): ?array
{
    $parsed = (new ReflectionMethod(IdentifierAuditSurface::class, 'parse'))->invoke(new IdentifierAuditSurface, $collection, $rule);

    expect($parsed === null || is_array($parsed))->toBeTrue();

    /** @var array{collection: string, paths: list<string>, rowKey: string|null, label: string}|null $parsed */
    return $parsed;
}

// --- rulesWithHandles() ---------------------------------------------------------

it('reads no rules from a document that is not a map', function (): void {
    $path = auditSurfaceBlueprint($this->auditSurfaceRoot, 'just a string');

    expect((new IdentifierAuditSurface)->rulesWithHandles($path))->toBe([]);
});

it('records each rule against the handle of the field it sits on', function (): void {
    $path = auditSurfaceBlueprint($this->auditSurfaceRoot, <<<'YAML'
        validate:
          - top_level_rule
        fields:
          -
            handle: npi
            field:
              validate:
                - 'unique_identifier:people,{id},npi'
                - 42
          -
            handle: dep_ids
            field:
              type: replicator
              validate:
                - 'unique_identifier_list:clinical_locations,{id},dep'
              sets:
                one:
                  fields:
                    -
                      handle: dep
                      field:
                        validate:
                          - dep_in_declared_list
        YAML);

    expect((new IdentifierAuditSurface)->rulesWithHandles($path))->toBe([
        ['handle' => '', 'rule' => 'top_level_rule'],
        ['handle' => 'npi', 'rule' => 'unique_identifier:people,{id},npi'],
        ['handle' => 'dep_ids', 'rule' => 'unique_identifier_list:clinical_locations,{id},dep'],
        ['handle' => 'dep', 'rule' => 'dep_in_declared_list'],
    ]);
});

// --- parse() ------------------------------------------------------------------

it('parses a single rule into a pool of paths', function (): void {
    expect(auditSurfaceParse('unique_identifier:people, {id}, workday_id ,, legacy_id '))->toBe([
        'collection' => 'people',
        'paths' => ['workday_id', 'legacy_id'],
        'rowKey' => null,
        'label' => 'people workday_id + legacy_id',
    ]);
});

it('parses a list rule into its row key', function (): void {
    expect(auditSurfaceParse('unique_identifier_list:clinical_locations,{id},dep'))->toBe([
        'collection' => 'clinical_locations',
        'paths' => [],
        'rowKey' => 'dep',
        'label' => 'clinical_locations list:dep',
    ]);
});

it('falls back to the blueprint collection when the rule names none', function (): void {
    expect(auditSurfaceParse('unique_identifier:,{id},npi', 'people')['collection'] ?? null)->toBe('people');
});

it('keeps a colon inside the rule parameters', function (): void {
    expect(auditSurfaceParse('unique_identifier:people,{id},data:npi')['paths'] ?? null)->toBe(['data:npi']);
});

it('parses no group from a rule that is not a uniqueness rule', function (string $rule): void {
    expect(auditSurfaceParse($rule))->toBeNull();
})->with([
    'no parameters' => ['unique_identifier'],
    'another rule with three parameters' => ['in:alpha,beta,gamma'],
    'no field to read' => ['unique_identifier:people,{id}'],
    'only a collection' => ['unique_identifier:people'],
    'an empty field list' => ['unique_identifier:people,{id}, ,'],
]);

// --- The person blueprint path and all() -------------------------------------------

it('reads the host override of the person blueprint when there is one', function (): void {
    $original = base_path();
    $override = $this->auditSurfaceRoot.'/resources/blueprints/vendor/collections/'.PeopleCollection::handle().'/person.yaml';
    File::ensureDirectoryExists(dirname($override));
    File::put($override, 'fields: []');

    try {
        app()->setBasePath($this->auditSurfaceRoot);

        $path = (new ReflectionMethod(IdentifierAuditSurface::class, 'servedBlueprintPath'))
            ->invoke(null, PeopleCollection::handle(), 'person', $this->auditSurfaceRoot.'/addon');
    } finally {
        app()->setBasePath($original);
    }

    // `resource_path()` joins the base path with the platform's separator, so compare the files, not the strings
    expect(is_string($path) ? realpath($path) : null)->toBe(realpath($override));
});

it('reads the add-on blueprint when the host has no override', function (): void {
    $path = (new ReflectionMethod(IdentifierAuditSurface::class, 'servedBlueprintPath'))
        ->invoke(null, 'clinical_locations', 'location', AetherClinicalServiceProvider::collectionBlueprintPath('clinical_locations'));

    // The clinical location blueprint ships in aether-clinical, and the site keeps no copy (#1612)
    expect(is_string($path) && is_file($path))->toBeTrue()
        ->and(is_string($path) ? realpath($path) : null)->toBe(realpath(base_path('vendor/uams-web/aether-clinical/resources/collection-blueprints/clinical_locations/location.yaml')));
});

it('lists every audited group once, as a list', function (): void {
    $groups = (new IdentifierAuditSurface)->all();

    expect($groups)->not->toBe([])
        ->and(array_keys($groups))->toBe(range(0, count($groups) - 1))
        ->and(array_unique(array_column($groups, 'label')))->toBe(array_column($groups, 'label'));
});
