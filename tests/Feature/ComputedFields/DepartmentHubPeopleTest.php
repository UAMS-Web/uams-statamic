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
 * End-to-end coverage for `people:audit-department-role-links` over the real
 * {@see DepartmentHubPeopleComputedValues} (UAMS-Web/uams-statamic-archive#1557), which the
 * command's own test stubs.
 *
 * The derivation itself ships in `uams-web/aether-people` and is covered by the
 * add-on's own tests (UAMS-Web/uams-statamic#1611). Fixtures live in an isolated
 * Stache, and the org-role → role-set mapping is the shipped `config/department_hub.php`.
 *
 * @covers \App\Console\Commands\AuditDepartmentPeopleRoleLinks
 *
 * @command  php artisan test --compact tests/Feature/ComputedFields/DepartmentHubPeopleTest.php
 */
uses(StacheIsolatedTestCase::class);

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

it('the audit command reports completeness and exits zero', function (): void {
    deptPerson('chair', [['type' => 'academic_leadership_role', 'department' => ['org-anesthesiology']]]);

    $command = artisan('people:audit-department-role-links');
    Assert::assertInstanceOf(PendingCommand::class, $command);

    $command
        ->expectsOutputToContain('job_title org-link completeness')
        ->assertExitCode(0);
});
