<?php

declare(strict_types=1);

namespace App\Support\ListingsManagement;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\Clinical\Support\ClinicalProviderProfileEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;

final readonly class ClinicalProviderEligibility implements ProviderEligibility
{
    public function __construct(private ClinicalProviderProfileEligibility $eligibility) {}

    #[\Override]
    public function qualifies(Entry $provider): bool
    {
        return $this->eligibility->qualifies($provider);
    }
}
