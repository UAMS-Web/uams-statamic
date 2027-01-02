<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\EmailBuilder\Policy\HealthPrivacyRules;
use App\Services\EmailBuilder\Policy\PolicyFields;
use App\Services\EmailBuilder\Policy\SendingPolicy;
use App\Services\EmailBuilder\SiteBrandResolver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Statamic\Events\EntryBlueprintFound;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider as EmailBuilderServiceProvider;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * Registers the site's health-privacy rules for campaign email with the email builder (#2418).
 *
 * It adds the rule pack, the fields the rules read, and the fundraising template, whose
 * footer carries the opt-out language ({@see SiteBrandResolver}).
 */
class CampaignEmailPolicyServiceProvider extends ServiceProvider
{
    /**
     * The fundraising template's handle, which is also its preflight profile.
     *
     * The add-on's `templates` config must not use it: a handle registered twice throws.
     */
    public const string FUNDRAISING_TEMPLATE = 'fundraising';

    /**
     * Read the policy from the config when it is resolved.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(SendingPolicy::class, SendingPolicy::fromConfig(...));
    }

    /**
     * Add the rules, the fields and the fundraising template.
     */
    public function boot(): void
    {
        // Check every campaign against the site's rules as well as the add-on's, and make an approval
        // cover the fields those rules read, so that changing one afterwards voids it (#2446)
        $this->callAfterResolving(PreflightRules::class, function (PreflightRules $rules): void {
            $rules->add($this->app->make(HealthPrivacyRules::class))->covers(
                campaign: [PolicyFields::PURPOSE, PolicyFields::PASTED_PROVENANCE, PolicyFields::PASTED_AUTHORIZATION_BASIS],
                lists: [PolicyFields::PROVENANCE, PolicyFields::AUTHORIZATION_BASIS],
            );
        });

        // Add the fields the rules read to the add-on's blueprints
        Event::listen(EntryBlueprintFound::class, PolicyFields::class);

        // Offer a fundraising template: the newsletter's layout and whichever of its sets are on
        $newsletter = EmailBuilderServiceProvider::BUILT_IN_TEMPLATES['newsletter'];
        $templates = $this->app->make(EmailTemplateRegistry::class);
        $sets = array_intersect($newsletter['sets'], $templates->offeredSets());
        if ($sets !== []) {
            $templates->register(self::FUNDRAISING_TEMPLATE, 'Fundraising', $newsletter['layout'], $sets, self::FUNDRAISING_TEMPLATE);
        }
    }
}
