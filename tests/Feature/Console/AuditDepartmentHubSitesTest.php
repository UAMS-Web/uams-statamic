<?php

declare(strict_types=1);

use App\Console\Commands\AuditDepartmentHubSites;
use Illuminate\Testing\PendingCommand;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use UAMSWeb\Aether\People\Organizations\DepartmentHubResolver;

use function Pest\Laravel\artisan;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(AuditDepartmentHubSites::class);

/**
 * Coverage for the `multisite:audit-department-hubs` command (UAMS-Web/uams-statamic-archive#1556),
 * which reports Departmental News Hub sites whose `schema_subject` is unpopulated.
 *
 * The resolver it reads is `uams-web/aether-people`'s {@see DepartmentHubResolver}, whose own
 * suite covers how a hub site and its missing `schema_subject` are found; these cases stub it.
 *
 * @command  php artisan test --compact tests/Feature/Console/AuditDepartmentHubSitesTest.php
 */

/**
 * Bind a resolver stub returning the given missing-hub list, then run the audit
 * command and return its PendingCommand for fluent assertions (narrowing the
 * PendingCommand|int union output mocking guarantees).
 *
 * @param  array<int, string>  $missing
 */
function runHubAudit(array $missing): PendingCommand
{
    $resolver = Mockery::mock(DepartmentHubResolver::class);
    $resolver->shouldReceive('hubSitesMissingSchemaSubject')->andReturn($missing);
    app()->instance(DepartmentHubResolver::class, $resolver);

    $pending = artisan('multisite:audit-department-hubs');
    Assert::assertInstanceOf(PendingCommand::class, $pending);

    return $pending;
}

it('audit command succeeds when every hub site is schema-complete', function () {
    runHubAudit([])
        ->expectsOutputToContain('All Departmental News Hub sites have a populated schema_subject.')
        ->assertExitCode(0);
});

it('audit command fails and lists hub sites missing a schema_subject', function () {
    runHubAudit(['broken_hub'])
        ->expectsOutputToContain(
            '1 Departmental News Hub site(s) are missing a schema_subject and would emit a broken entity node:'
        )
        ->expectsOutputToContain('  - broken_hub')
        ->assertExitCode(1);
});
