<?php

declare(strict_types=1);

namespace App\Services\ComputedFields\Registration;

use App\Support\People\CertificationActivityValidity;
use App\Support\People\PersonKnowsAboutComputer;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\People\Support\PeopleCollection;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: RemoveMethodCall
/**
 * Registers people-only collection computeds: certifications merge and
 * `knows_about_*` fields.
 */
final readonly class PeopleOnlyCollectionComputedsRegistrar
{
    /**
     * @param  CertificationActivityValidity  $certificationActivityValidity  Merges virtual certification validity fields into replicator rows.
     * @param  PersonKnowsAboutComputer  $personKnowsAboutComputer  Derives knows_about terms, entries, and strings for people entries.
     */
    public function __construct(
        private CertificationActivityValidity $certificationActivityValidity,
        private PersonKnowsAboutComputer $personKnowsAboutComputer
    ) {}

    /**
     * Register all people collection computeds that do not apply to providers entries.
     */
    public function register(): void
    {
        // Register certifications replicator merge for virtual activity computeds
        Collection::computed(
            PeopleCollection::handle(),
            'certifications',
            fn (Entry $_entry, mixed $stored): mixed => $this->certificationActivityValidity
                ->mergeIntoCertificationsRows($stored)
        );

        // The clinical provider profile eligibility flag is registered by
        // `uams-web/aether-clinical` (UAMS-Web/uams-statamic#1612)

        // Register knows_about taxonomy term id list computed
        Collection::computed(
            PeopleCollection::handle(),
            'knows_about_terms',
            $this->personKnowsAboutComputer->computeTerms(...)
        );

        // Register knows_about related entry id list computed
        Collection::computed(
            PeopleCollection::handle(),
            'knows_about_entries',
            $this->personKnowsAboutComputer->computeEntries(...)
        );

        // Register knows_about free-text research string list computed
        Collection::computed(
            PeopleCollection::handle(),
            'knows_about_strings',
            $this->personKnowsAboutComputer->computeStrings(...)
        );
    }
}
