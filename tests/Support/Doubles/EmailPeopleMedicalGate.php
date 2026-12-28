<?php

declare(strict_types=1);

namespace Tests\Support\Doubles;

use Statamic\Entries\Entry;
use Statamic\Sites\Site;
use UAMSWeb\Aether\People\Lenses\LensGate;

/**
 * Admits only the person whose slug is `leonard-mccoy`, and only on the site `spock`.
 */
final class EmailPeopleMedicalGate implements LensGate
{
    public function passes(Entry $person, Site $site): bool
    {
        return $person->slug() === 'leonard-mccoy' && $site->handle() === 'spock';
    }
}
