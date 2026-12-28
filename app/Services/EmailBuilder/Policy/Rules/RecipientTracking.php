<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Policy\Rules;

use App\Services\EmailBuilder\Policy\Audience;
use App\Services\EmailBuilder\Policy\SendingPolicy;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Tracking;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block per-recipient tracking on a patient-facing template (#2418).
 */
final readonly class RecipientTracking implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'uams.recipient_tracking';

    /**
     * The authority the rule enforces.
     */
    public const string AUTHORITY = 'UAMS campaign email decision of 2026-07-30: per-recipient tracking is not used on patient-facing templates';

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
        $template = $campaign->source->template;

        return Audience::field($campaign->entry, 'tracking') === Tracking::PerRecipient->value && $this->policy->isPatientFacing($template->handle)
            ? [Finding::blocker(self::ID, "Per-recipient tracking cannot be used on the '{$template->label}' template, which is treated as patient-facing. Choose aggregate-only tracking.", self::AUTHORITY)]
            : [];
    }
}
