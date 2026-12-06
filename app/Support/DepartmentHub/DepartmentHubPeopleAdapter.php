<?php

declare(strict_types=1);

namespace App\Support\DepartmentHub;

use Statamic\Entries\Entry;
use Statamic\Entries\EntryCollection;
use UAMSWeb\Aether\People\ComputedFields\DepartmentHub\DepartmentHubPeopleComputedValues;
use UAMSWeb\Aether\Shared\Contracts\DepartmentHubPeopleLookup;

/**
 * Answers `aether-shared`'s department hub people lookup through `aether-people`'s
 * {@see DepartmentHubPeopleComputedValues} (#1819).
 *
 * `aether-posts` reads a department's leadership through this contract from v0.3.0.
 * `aether-people` binds it itself from v0.11.0, which the site takes with `aether-clinical`
 * (#1612); until then this adapter binds it, and #1612 deletes it.
 */
final readonly class DepartmentHubPeopleAdapter implements DepartmentHubPeopleLookup
{
    /**
     * @param  DepartmentHubPeopleComputedValues  $values  The add-on's department roster reader.
     */
    public function __construct(private DepartmentHubPeopleComputedValues $values) {}

    /**
     * Every person linked to the organization, leadership first.
     */
    #[\Override]
    public function resolvePeople(Entry $organization): EntryCollection
    {
        return $this->values->resolvePeople($organization);
    }

    /**
     * The people holding a leadership role in the organization.
     */
    #[\Override]
    public function resolveLeadership(Entry $organization): EntryCollection
    {
        return $this->values->resolveLeadership($organization);
    }
}
