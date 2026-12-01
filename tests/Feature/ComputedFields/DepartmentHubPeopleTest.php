<?php

declare(strict_types=1);

use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\People\ComputedFields\DepartmentHub\DepartmentHubPeopleComputedValues;

use function Pest\Laravel\artisan;

/**
 * Coverage of the Departmental News Hub people zone (UAMS-Web/uams-statamic-archive#1557)
 * as this site configures it: the add-on's {@see DepartmentHubPeopleComputedValues}
 * driven by the site's own `config/department_hub.php`, which overrides the add-on's
 * default, across the academic, service-line and institutional org kinds and an
 * unmapped one; and `people:audit-department-role-links` end to end over it.
 *
 * The derivation itself ships in `uams-web/aether-people` and its other cases are
 * covered by the add-on's own tests (UAMS-Web/uams-statamic#1611). Fixtures live in
 * an isolated Stache.
 *
 * @covers \App\Console\Commands\AuditDepartmentPeopleRoleLinks
 *
 * @command  php artisan test --compact tests/Feature/ComputedFields/DepartmentHubPeopleTest.php
 */
uses(StacheIsolatedTestCase::class);

/** Resolve the people-zone service. */
function deptPeopleSvc(): DepartmentHubPeopleComputedValues
{
    return app(DepartmentHubPeopleComputedValues::class);
}

/** Create an `organizations` entry (default site) with the given id/role. */
function deptOrg(string $id, string $role): EntryObject
{
    /** @var EntryObject $entry */
    $entry = Entry::make();
    /** @var EntryObject $entry */
    $entry = $entry->collection('organizations');
    /** @var EntryObject $entry */
    $entry = $entry->id($id);
    /** @var EntryObject $entry */
    $entry = $entry->slug($id);
    /** @var EntryObject $entry */
    $entry = $entry->locale('default');
    /** @var EntryObject $entry */
    $entry = $entry->published(true);
    /** @var EntryObject $entry */
    $entry = $entry->data(['title' => 'Org '.$id, 'organization_role' => $role]);
    $entry->saveQuietly();

    return $entry;
}

/**
 * Create a `people` entry with the given `job_title` replicator rows.
 *
 * @param  array<int, array<string, mixed>>  $jobTitle  Replicator rows (each a `type` + link).
 */
function deptPerson(string $id, array $jobTitle, bool $published = true): void
{
    /** @var EntryObject $entry */
    $entry = Entry::make();
    /** @var EntryObject $entry */
    $entry = $entry->collection('people');
    /** @var EntryObject $entry */
    $entry = $entry->id($id);
    /** @var EntryObject $entry */
    $entry = $entry->slug($id);
    /** @var EntryObject $entry */
    $entry = $entry->locale('default');
    /** @var EntryObject $entry */
    $entry = $entry->published($published);
    /** @var EntryObject $entry */
    $entry = $entry->data(['title' => 'Person '.$id, 'job_title' => $jobTitle]);
    $entry->saveQuietly();
}

/**
 * Map a resolved people value (a service `EntryCollection`, or a computed field's
 * augmented value) to entry ids (order-sensitive).
 *
 * @return array<int, string>
 */
function deptPeopleIds(mixed $people): array
{
    if (! is_iterable($people)) {
        return [];
    }

    $ids = [];

    foreach ($people as $entry) {
        if ($entry instanceof EntryObject && \is_string($entry->id())) {
            $ids[] = $entry->id();
        }
    }

    return $ids;
}

beforeEach(function (): void {
    foreach (['organizations', 'people'] as $handle) {
        /** @var Collection $collection */
        $collection = CollectionFacade::make($handle);
        /** @var Collection $collection */
        $collection = $collection->title(ucfirst($handle));
        /** @var Collection $collection */
        $collection = $collection->sites(['default']);
        $collection->save();
    }
});

it('derives an academic department leadership first, then faculty', function (): void {
    $org = deptOrg('org-anesthesiology', 'department_academic');

    deptPerson('prof', [['type' => 'faculty_role_title', 'department' => ['org-anesthesiology']]]);
    deptPerson('chair', [['type' => 'academic_leadership_role', 'department' => ['org-anesthesiology']]]);
    // A faculty member of a different department must not surface.
    deptPerson('other', [['type' => 'faculty_role_title', 'department' => ['org-cardio']]]);

    $people = deptPeopleSvc()->resolvePeople($org);

    // Leadership (chair) first, then faculty (prof); the other department excluded.
    expect(deptPeopleIds($people))->toBe(['chair', 'prof']);
});

it('derives a service line clinical leadership', function (): void {
    $org = deptOrg('org-heart', 'service_line');

    deptPerson('sl-lead', [['type' => 'clinical_leadership_role', 'service_line' => ['org-heart']]]);
    // An academic role naming the same id must not match a service-line org
    // (the mapping selects the clinical set + service_line link only).
    deptPerson('academic', [['type' => 'faculty_role_title', 'department' => ['org-heart']]]);

    expect(deptPeopleIds(deptPeopleSvc()->resolvePeople($org)))->toBe(['sl-lead']);
});

it('derives an institutional department leadership then general role', function (): void {
    $org = deptOrg('org-hr', 'department_institutional');

    deptPerson('inst-member', [['type' => 'institutional_role', 'department' => ['org-hr']]]);
    deptPerson('inst-lead', [['type' => 'institutional_leadership_role', 'department' => ['org-hr']]]);

    expect(deptPeopleIds(deptPeopleSvc()->resolvePeople($org)))->toBe(['inst-lead', 'inst-member']);
});

it('omits the people zone for an unmapped org role', function (): void {
    $org = deptOrg('org-brand', 'brand');

    deptPerson('someone', [['type' => 'academic_leadership_role', 'department' => ['org-brand']]]);

    expect(deptPeopleIds(deptPeopleSvc()->resolvePeople($org)))->toBe([]);
});

it('the audit command reports completeness and exits zero', function (): void {
    deptPerson('chair', [['type' => 'academic_leadership_role', 'department' => ['org-anesthesiology']]]);

    $command = artisan('people:audit-department-role-links');
    Assert::assertInstanceOf(PendingCommand::class, $command);

    $command
        ->expectsOutputToContain('job_title org-link completeness')
        ->assertExitCode(0);
});
