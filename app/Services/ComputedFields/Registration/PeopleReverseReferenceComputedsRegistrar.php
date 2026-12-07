<?php

declare(strict_types=1);

namespace App\Services\ComputedFields\Registration;

use App\Services\ComputedFields\Reverse\PeopleReverseReferenceComputedValues;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\People\Support\PeopleCollection;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: RemoveMethodCall
/**
 * Registers the `people` reverse-reference computed (UAMS-Web/uams-statamic-archive#1374): `credited_content`,
 * the content that credits this person in a creator role, derived on read by
 * {@see PeopleReverseReferenceComputedValues} (no stored back-reference).
 *
 * It no longer registers `clinical_provider_entry`: that computed read the empty provider
 * collection #1609 removed, so the field `aether-people` declares now has no value.
 */
final readonly class PeopleReverseReferenceComputedsRegistrar
{
    /**
     * The collection that receives the reverse-reference computeds.
     */
    private static function collectionHandle(): string
    {
        return PeopleCollection::handle();
    }

    /**
     * @param  PeopleReverseReferenceComputedValues  $reverse  Resolves each reverse set.
     */
    public function __construct(
        private PeopleReverseReferenceComputedValues $reverse
    ) {}

    /**
     * Register the people reverse-reference computed.
     */
    public function register(): void
    {
        // Cache the injected service for readable first-class-callable bindings.
        $reverse = $this->reverse;

        // Content that credits this person in any creator role.
        Collection::computed(
            self::collectionHandle(),
            'credited_content',
            $reverse->resolveCreditedContent(...)
        );
    }
}
