<?php

declare(strict_types=1);

namespace App\Support\ListingsManagement;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\Clinical\Locations\SystemLocationClosures;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;

final readonly class ClinicSpecialHoursSource implements SpecialHoursSource
{
    public function __construct(private SystemLocationClosures $closures) {}

    /**
     * @return array<int, mixed>
     */
    #[\Override]
    public function rowsFor(Entry $location, mixed $rows): array
    {
        return $this->closures->effectiveSpecialHours($rows, $location->get('system_closures'));
    }
}
