<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder;

use App\Providers\CampaignEmailPolicyServiceProvider;
use App\Services\EmailBuilder\Policy\SendingPolicy;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site as SiteFacade;
use Statamic\Globals\Variables;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\MultisiteIdentities\Support\IdentityGlobalSet;
use UAMSWeb\Aether\MultisiteIdentities\Support\Imaging\BrandLogoRasterizer;
use UAMSWeb\Aether\MultisiteIdentities\Support\LogoSettings;

/**
 * Reads a sending site's email brand values from its identity global (#2341).
 *
 * The lockup follows the site's `subject`, as the web header does:
 *
 * - `root`: the site's own header logo, with no parent entity.
 * - `major_entity`: the site's own footer logo, with no parent entity.
 * - `sub_entity`: the site's own footer logo, under the nearest ancestor site whose
 *   subject is `root` or `major_entity`, named with that site's lockup.
 * - `non_entity`, or no subject: the site's name alone.
 *
 * A lockup is the logo group's horizontal `dark` variant, the one drawn on a light
 * background, sent as a PNG because mail clients do not show SVG. A logo is used only
 * where the site sets it itself: an inherited logo belongs to an ancestor.
 *
 * The postal address is the site's own Mailing Address (`mailing_address`), never an
 * ancestor's and never another address field. A site without one gets no address, and the
 * add-on's preflight blocks its campaigns, naming where to set it.
 *
 * A campaign on the fundraising template carries the policy's opt-out language as footer
 * notices, which no field of the campaign can change (#2418).
 */
final readonly class SiteBrandResolver implements BrandResolver
{
    /**
     * The PNG height, in pixels, a lockup is rasterized to: twice the email's display
     * height for a sharp image on a high-density screen.
     */
    private const int LOGO_HEIGHT = 100;

    /**
     * Where a site's postal address is kept, named so an editor can fix a missing one.
     */
    private const string POSTAL_ADDRESS_SOURCE = "the Mailing Address in the site's UAMS Multisite Settings global (Contact Information)";

    /**
     * Hold the rasterizer that turns an SVG lockup into a PNG, and the sending policy.
     *
     * @param  BrandLogoRasterizer  $rasterizer  The identities add-on's logo rasterizer.
     * @param  SendingPolicy  $policy  The site's policy, for the fundraising opt-out language.
     */
    public function __construct(private BrandLogoRasterizer $rasterizer, private SendingPolicy $policy) {}

    /**
     * The brand values a campaign from a site, on a template, carries.
     *
     * @param  Site  $site  The sending site.
     * @param  EmailTemplate  $template  The campaign's template, whose profile decides the footer notices.
     */
    #[\Override]
    public function resolve(Site $site, EmailTemplate $template): BrandValues
    {
        // The fundraising template's footer carries the opt-out language
        $notices = $template->profile === CampaignEmailPolicyServiceProvider::FUNDRAISING_TEMPLATE ? $this->policy->fundraisingNotices() : [];

        // Read the site's identity variables; without them the site has only its name
        $siteName = self::nameOf($site);
        $variables = GlobalSet::findByHandle(IdentityGlobalSet::handle())?->in($site->handle());
        if (! $variables instanceof Variables) {
            return new BrandValues(siteName: $siteName, postalAddressSource: self::POSTAL_ADDRESS_SOURCE, notices: $notices);
        }

        // Pick the site's lockup and, for a sub-entity, its parent's
        $subject = EmailBrandFormat::text($variables->value('subject'));
        $parent = $subject === 'sub_entity' ? $this->parentOf($variables) : null;

        return new BrandValues(
            siteName: $siteName,
            logoUrl: $this->lockupUrl($variables, $subject, $site),
            logoAlt: $siteName,
            parentName: $parent['name'] ?? null,
            parentLogoUrl: $parent['logo_url'] ?? null,
            postalAddress: EmailBrandFormat::addressLines($variables->get('mailing_address')),
            postalAddressSource: self::POSTAL_ADDRESS_SOURCE,
            notices: $notices,
        );
    }

    /**
     * The nearest ancestor site whose subject is `root` or `major_entity`, by name and lockup.
     *
     * @param  Variables  $variables  The sub-entity site's identity variables.
     * @return array{name: string, logo_url: ?string}|null
     */
    private function parentOf(Variables $variables): ?array
    {
        // Walk up the site chain to the first entity that a sub-entity sits under
        $ancestor = $variables->origin();
        while ($ancestor instanceof Variables) {
            $subject = EmailBrandFormat::text($ancestor->value('subject'));
            $site = SiteFacade::get($ancestor->locale());

            // Every localization of the identity global is keyed by a configured site, so the
            // site always exists; the check narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            if (($subject === 'root' || $subject === 'major_entity') && $site instanceof Site) {
                return ['name' => self::nameOf($site), 'logo_url' => $this->lockupUrl($ancestor, $subject, $site)];
            }

            $ancestor = $ancestor->origin();
        }

        return null;
    }

    /**
     * The absolute PNG address of a site's own lockup for its subject, or null.
     *
     * @param  Variables  $variables  The site's identity variables.
     * @param  ?string  $subject  The site's subject.
     * @param  Site  $site  The site, whose address makes a relative image address absolute.
     */
    private function lockupUrl(Variables $variables, ?string $subject, Site $site): ?string
    {
        // Only the site's own value: an inherited logo is an ancestor's lockup
        $field = match ($subject) {
            'root' => LogoSettings::headerLogoField(),
            'major_entity', 'sub_entity' => LogoSettings::footerLogoField(),
            default => null,
        };
        $path = $field === null ? null : EmailBrandFormat::text(data_get($variables->get($field), 'horizontal.dark'));

        // Rasterize the lockup to a PNG at the email's height
        $asset = $path === null ? null : AssetFacade::find(LogoSettings::container().'::'.$path);
        $url = $this->rasterizer->fallbackUrl($asset, self::LOGO_HEIGHT);

        // Make it absolute against the site's own address
        $siteUrl = $site->absoluteUrl();

        return $url === null || ! \is_string($siteUrl) ? null : EmailBrandFormat::absoluteUrl($url, $siteUrl);
    }

    /**
     * A site's name, which Statamic falls back to the site's handle.
     *
     * @param  Site  $site  The site.
     */
    private static function nameOf(Site $site): string
    {
        // A site always has a name or a handle, so the empty default is never used
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return EmailBrandFormat::text($site->name()) ?? '';
    }
}
