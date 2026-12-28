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
 * Block a fundraising campaign whose footer does not carry the opt-out language (#2418).
 */
final readonly class FundraisingOptOut implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'uams.fundraising_opt_out';

    /**
     * The authority the rule enforces.
     */
    public const string AUTHORITY = 'HIPAA Privacy Rule, 45 CFR 164.514(f)(2): each fundraising communication tells the recipient how to opt out of the next';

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
        if (Audience::field($campaign->entry, PolicyFields::PURPOSE) !== SendingPolicy::FUNDRAISING) {
            return [];
        }

        // The footer prints every brand notice, so the opt-out is in the email when it is among them
        $notices = $this->policy->fundraisingNotices();
        if ($notices === []) {
            return [Finding::blocker(self::ID, 'The site has no fundraising opt-out language set, so no fundraising campaign can be sent.', self::AUTHORITY)];
        }

        return array_diff($notices, $campaign->source->brand->notices) === []
            ? []
            : [Finding::blocker(self::ID, 'A fundraising campaign must be written on the Fundraising template, whose footer carries the opt-out language.', self::AUTHORITY)];
    }
}
