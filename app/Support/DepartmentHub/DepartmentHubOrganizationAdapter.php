<?php

declare(strict_types=1);

namespace App\Support\DepartmentHub;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\People\Organizations\DepartmentHubResolver;
use UAMSWeb\Aether\Shared\Contracts\DepartmentHubOrganizationLookup;

/**
 * Answers `aether-shared`'s department hub organization lookup through `aether-people`'s
 * {@see DepartmentHubResolver} (#1819).
 *
 * `aether-posts` reads a site's department through this contract from v0.3.0. `aether-people`
 * binds it itself from v0.11.0, which the site takes with `aether-clinical` (#1612); until then
 * this adapter binds it, and #1612 deletes it.
 */
final readonly class DepartmentHubOrganizationAdapter implements DepartmentHubOrganizationLookup
{
    /**
     * @param  DepartmentHubResolver  $resolver  The add-on's resolver for a site's department.
     */
    public function __construct(private DepartmentHubResolver $resolver) {}

    /**
     * The organization entry a site's department hub belongs to, if one is set.
     */
    #[\Override]
    public function organization(string $siteHandle): ?Entry
    {
        return $this->resolver->organization($siteHandle);
    }
}
