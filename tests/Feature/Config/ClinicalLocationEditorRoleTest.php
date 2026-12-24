<?php

declare(strict_types=1);

use Statamic\Facades\YAML;
use Tests\TestCase;

uses(TestCase::class);

/**
 * UAMS-Web/uams-statamic#2360: `UAMS-Web/uams-statamic#2077` decided that one dedicated role carries
 * the `clinical_locations` permissions and that no existing role is widened. A role that held one
 * would put every location in reach of each of its members who is not in a group scoped to
 * organizations, so the cases below fail when any other role gains one, and pin what the
 * dedicated role grants.
 *
 * @command  php artisan test --compact tests/Feature/Config/ClinicalLocationEditorRoleTest.php
 */

/**
 * The role `UAMS-Web/uams-statamic#2077` decided carries the `clinical_locations` permissions.
 */
const CLINICAL_LOCATION_EDITOR_ROLE = 'clinical_location_editor';

/**
 * Every role in `resources/users/roles.yaml`, keyed by handle.
 *
 * @return array<string, array{title?: string, permissions?: list<string>}>
 */
function clinicalLocationRoles(): array
{
    /** @var array<string, array{title?: string, permissions?: list<string>}> $roles */
    $roles = YAML::file(resource_path('users/roles.yaml'))->parse();

    return $roles;
}

/**
 * The permissions in a list that name the `clinical_locations` collection.
 *
 * @param  list<string>  $permissions
 * @return list<string>
 */
function clinicalLocationPermissionsIn(array $permissions): array
{
    return array_values(array_filter(
        $permissions,
        static fn (string $permission): bool => preg_match('/(^|\s)clinical_locations(\s|$)/', $permission) === 1,
    ));
}

it('grants the clinical location editor role only viewing and editing locations on the health site', function (): void {
    $role = clinicalLocationRoles()[CLINICAL_LOCATION_EDITOR_ROLE] ?? null;

    expect($role)->not->toBeNull()
        ->and($role['title'] ?? null)->toBe('Clinical location editor')
        ->and($role['permissions'] ?? [])->toBe([
            'access cp',
            'view clinical_locations entries',
            'edit clinical_locations entries',
            'access health site',
        ]);
})->coversNothing();

it('finds the clinical_locations permissions the dedicated role holds', function (): void {
    // Show the matcher finds a grant before trusting its empty result for the other roles
    $permissions = clinicalLocationRoles()[CLINICAL_LOCATION_EDITOR_ROLE]['permissions'] ?? [];

    expect(clinicalLocationPermissionsIn($permissions))->toBe([
        'view clinical_locations entries',
        'edit clinical_locations entries',
    ])->and(clinicalLocationPermissionsIn(['view clinical_locations_archive entries', 'view people entries']))->toBe([]);
})->coversNothing();

it('grants no clinical_locations permission through any other role', function (): void {
    $granted = [];

    // Collect every clinical_locations grant outside the dedicated role
    foreach (clinicalLocationRoles() as $handle => $role) {
        if ($handle === CLINICAL_LOCATION_EDITOR_ROLE) {
            continue;
        }

        foreach (clinicalLocationPermissionsIn($role['permissions'] ?? []) as $permission) {
            $granted[] = sprintf('%s: %s', $handle, $permission);
        }
    }

    expect($granted)->toBe([]);
})->coversNothing();
