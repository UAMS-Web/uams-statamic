<?php

declare(strict_types=1);

use App\Console\Commands\AuditDepartmentHubSites;
use Illuminate\Testing\PendingCommand;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Assert;
use Statamic\Facades\Blueprint;
use Statamic\Fields\Field;
use Tests\TestCase;
use UAMSWeb\Aether\People\Organizations\DepartmentHubResolver;

use function Pest\Laravel\artisan;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

// Explicitly define the target class for this file
covers(AuditDepartmentHubSites::class);

/**
 * The site's side of the site→`organizations` bridge (UAMS-Web/uams-statamic-archive#1556): the per-site
 * `department_organization` global field and the `schema_subject` population audit.
 *
 * {@see DepartmentHubResolver}, which reads that field, ships in `uams-web/aether-people`
 * and is covered by the add-on's own tests (UAMS-Web/uams-statamic#1611).
 *
 * @command  php artisan test --compact tests/Feature/Support/Multisite/DepartmentHubResolverTest.php
 */

// -----------------------------------------------------------------------------
// Global blueprint field
// -----------------------------------------------------------------------------

it('exposes a single-value department_organization field scoped to department-unit roles', function () {
    /** @var Statamic\Fields\Blueprint $bp */
    $bp = Blueprint::find('globals.uams_multisite_settings');
    expect($bp)->not->toBeNull();

    /** @var ?Field $field */
    $field = $bp->fields()->all()->get('department_organization');
    expect($field)->not->toBeNull();

    /** @var Field $field */
    expect($field->type())->toBe('entries');

    $config = $field->config();
    expect($config['collections'] ?? null)->toBe(['organizations']);
    expect($config['max_items'] ?? null)->toBe(1);
    expect($config['query_scopes'] ?? [])->toContain('entries_by_organization_role_department_unit');
    // Localizable so each site sets its own hub organization.
    expect($config['localizable'] ?? null)->toBeTrue();
});

// -----------------------------------------------------------------------------
// Audit command
// -----------------------------------------------------------------------------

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
