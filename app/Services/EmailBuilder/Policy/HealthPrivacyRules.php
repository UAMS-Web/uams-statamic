<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Policy;

use App\Services\EmailBuilder\Policy\Rules\AuthorizationBasis;
use App\Services\EmailBuilder\Policy\Rules\FundraisingOptOut;
use App\Services\EmailBuilder\Policy\Rules\PurposeAndProvenance;
use App\Services\EmailBuilder\Policy\Rules\RecipientTracking;
use UAMSWeb\Aether\EmailBuilder\Preflight\RulePack;

/**
 * The site's health-privacy preflight rules, beside the add-on's generic ones (#2418).
 */
final readonly class HealthPrivacyRules implements RulePack
{
    /**
     * Hold the policy the rules enforce.
     *
     * @param  SendingPolicy  $policy  The site's policy.
     */
    public function __construct(private SendingPolicy $policy) {}

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function rules(): array
    {
        return [
            new AuthorizationBasis($this->policy),
            new PurposeAndProvenance($this->policy),
            new FundraisingOptOut($this->policy),
            new RecipientTracking($this->policy),
        ];
    }
}
