<?php

declare(strict_types=1);

use App\Console\Commands\AuditDepartmentPeopleRoleLinks;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\artisan;

/**
 * End-to-end coverage for the `people:audit-department-role-links` command (UAMS-Web/uams-statamic-archive#1557)
 * against the real people-zone service from `uams-web/aether-people`, so a change to the
 * report the service returns fails here as well as in the add-on's suite.
 *
 * `AuditDepartmentPeopleRoleLinksTest` covers the command's output with the service mocked.
 *
 * @covers \App\Console\Commands\AuditDepartmentPeopleRoleLinks
 *
 * @command  php artisan test --compact tests/Feature/Console/AuditDepartmentPeopleRoleLinksReportTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(AuditDepartmentPeopleRoleLinks::class);

/**
 * Create a `people` entry with the given `job_title` replicator rows.
 *
 * @param  array<int, array<string, mixed>>  $jobTitle  Replicator rows (each a `type` + link).
 */
function roleLinkReportPerson(string $id, array $jobTitle): void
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
    $entry = $entry->published(true);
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
    roleLinkReportPerson('chair', [['type' => 'academic_leadership_role', 'department' => ['org-anesthesiology']]]);

    $command = artisan('people:audit-department-role-links');
    Assert::assertInstanceOf(PendingCommand::class, $command);

    $command
        ->expectsOutputToContain('job_title org-link completeness')
        ->assertExitCode(0);
});
