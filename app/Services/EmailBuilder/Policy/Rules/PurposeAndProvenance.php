<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Policy\Rules;

use App\Services\EmailBuilder\Policy\Audience;
use App\Services\EmailBuilder\Policy\PolicyFields;
use App\Services\EmailBuilder\Policy\SendingPolicy;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a campaign whose purpose may not be sent to where its addresses came from (#2418).
 */
final readonly class PurposeAndProvenance implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'uams.purpose_and_provenance';

    /**
     * The authority the rule enforces.
     */
    public const string AUTHORITY = 'HIPAA Privacy Rule, 45 CFR 164.502(a), and the UAMS policy on which campaign purposes each list provenance permits';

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
        // Without a purpose there is nothing to check the addresses against
        $purposes = $this->policy->purposes();
        $purpose = Audience::field($campaign->entry, PolicyFields::PURPOSE);
        if (! isset($purposes[$purpose])) {
            return [Finding::blocker(self::ID, 'The campaign has no purpose the policy lists. Pick one on the Sending tab.', self::AUTHORITY)];
        }

        // Check the purpose against each group of addresses
        $provenances = $this->policy->provenances();
        $findings = [];
        foreach (Audience::of($campaign) as $audience) {
            if (! isset($provenances[$audience->provenance])) {
                $findings[] = Finding::blocker(self::ID, "No provenance the policy lists is recorded for {$audience->name}. Record where the addresses came from.", self::AUTHORITY);
            } elseif (! $this->policy->permits($purpose, $audience->provenance)) {
                $findings[] = Finding::blocker(
                    self::ID,
                    "UAMS policy does not permit the purpose '{$purposes[$purpose]}' for {$audience->name}, whose provenance is '{$provenances[$audience->provenance]}'.",
                    self::AUTHORITY,
                );
            }
        }

        return $findings;
    }
}
