<?php

declare(strict_types=1);

namespace App\Stache;

use Statamic\Entries\Entry;
use Statamic\Stache\Indexes\Value;

/**
 * Index the People list's stored filter values without resolving every profile's blueprint.
 */
final class PeopleListingIndex extends Value
{
    #[\Override]
    public function getItemValue(mixed $item): mixed
    {
        if (! $item instanceof Entry || ! is_string($this->name)) {
            return parent::getItemValue($item);
        }

        $value = $item->value($this->name);

        // Match the multiple-entries field's query normalization for group memberships.
        if ($this->name === 'people_groups') {
            return match (true) {
                ! $value => null,
                is_array($value) => array_filter($value),
                default => [$value],
            };
        }

        return $value;
    }
}
