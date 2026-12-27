<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Policy\Rules;

use App\Services\EmailBuilder\Policy\Audience;
use App\Services\EmailBuilder\Policy\SendingPolicy;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a campaign to patient-derived addresses with no recorded authorization basis (#2418).
 */
final readonly class AuthorizationBasis implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'uams.authorization_basis';

    /**
     * The authority the rule enforces.
     */
    public const string AUTHORITY = 'HIPAA Privacy Rule, 45 CFR 164.502(a) and 164.508: protected health information is used only as the rule permits or the patient authorizes';

    /**
     * Hold the policy.
     *
     * @param  SendingPolicy  $policy  The site's policy.
     */
    public function __construct(private SendingPolicy $policy) {}

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function check(PreflightCampaign $campaign): array
    {
        $provenances = $this->policy->provenances();
        $findings = [];
        foreach (Audience::of($campaign) as $audience) {
            // An audience with no known provenance is the purpose rule's to block
            if (! isset($provenances[$audience->provenance]) || $audience->authorizationBasis !== '' || ! $this->policy->needsAuthorization($audience->provenance)) {
                continue;
            }

            $findings[] = Finding::blocker(
                self::ID,
                "No authorization basis is recorded for {$audience->name}, which may come from patient records. Record it beside the provenance.",
                self::AUTHORITY,
            );
        }

        return $findings;
    }
}
