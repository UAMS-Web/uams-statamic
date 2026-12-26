<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder;

use Statamic\Assets\Asset;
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
 * The postal address is the first row of the site's physical addresses, the address the
 * web footer shows, inherited from the nearest ancestor that sets one.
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
    private const string POSTAL_ADDRESS_SOURCE = "the site's UAMS Multisite Settings global, Contact Information, Additional Physical Addresses";

    /**
     * Hold the rasterizer that turns an SVG lockup into a PNG.
     *
     * @param  BrandLogoRasterizer  $rasterizer  The identities add-on's logo rasterizer.
     */
    public function __construct(private BrandLogoRasterizer $rasterizer) {}

    /**
     * The brand values a campaign from a site, on a template, carries.
     *
     * @param  Site  $site  The sending site.
     * @param  EmailTemplate  $template  The campaign's template; no site notice depends on it yet.
     */
    #[\Override]
    public function resolve(Site $site, EmailTemplate $template): BrandValues
    {
        // Read the site's identity variables; without them the site has only its name
        $siteName = self::text($site->name()) ?? self::text($site->handle()) ?? '';
        $variables = GlobalSet::findByHandle(IdentityGlobalSet::handle())?->in(self::text($site->handle()) ?? '');
        if (! $variables instanceof Variables) {
            return new BrandValues(siteName: $siteName, postalAddressSource: self::POSTAL_ADDRESS_SOURCE);
        }

        // Pick the site's lockup and, for a sub-entity, its parent's
        $subject = self::text($variables->value('subject'));
        $parent = $subject === 'sub_entity' ? $this->parentOf($variables) : null;

        return new BrandValues(
            siteName: $siteName,
            logoUrl: $this->lockupUrl($variables, $subject, $site),
            logoAlt: $siteName,
            parentName: $parent['name'] ?? null,
            parentLogoUrl: $parent['logo_url'] ?? null,
            postalAddress: self::postalAddress($variables),
            postalAddressSource: self::POSTAL_ADDRESS_SOURCE,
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
            $subject = self::text($ancestor->value('subject'));
            $site = SiteFacade::get(self::text($ancestor->locale()) ?? '');
            if (($subject === 'root' || $subject === 'major_entity') && $site instanceof Site) {
                return [
                    'name' => self::text($site->name()) ?? self::text($site->handle()) ?? '',
                    'logo_url' => $this->lockupUrl($ancestor, $subject, $site),
                ];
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
        $field = match ($subject) {
            'root' => LogoSettings::headerLogoField(),
            'major_entity', 'sub_entity' => LogoSettings::footerLogoField(),
            default => null,
        };
        if ($field === null) {
            return null;
        }

        // Only the site's own value: an inherited logo is an ancestor's lockup
        $group = $variables->get($field);
        $path = \is_array($group) && \is_array($group['horizontal'] ?? null) ? self::text($group['horizontal']['dark'] ?? null) : null;
        if ($path === null) {
            return null;
        }

        $asset = AssetFacade::find(LogoSettings::container().'::'.$path);
        $url = $asset instanceof Asset ? $this->rasterizer->fallbackUrl($asset, self::LOGO_HEIGHT) : null;

        return $url === null ? null : self::absolute($url, $site);
    }

    /**
     * The first physical address's lines, inherited from the nearest site that sets one.
     *
     * @param  Variables  $variables  The site's identity variables.
     * @return list<string>
     */
    private static function postalAddress(Variables $variables): array
    {
        $rows = $variables->value('physical_address');
        $first = \is_array($rows) ? reset($rows) : false;
        $address = \is_array($first) && \is_array($first['address_group'] ?? null) ? $first['address_group'] : [];

        // Street, then "City, ST 00000", then the country where it is not the United States
        $street = implode(', ', array_filter([self::text($address['street_address_1'] ?? null), self::text($address['street_address_2'] ?? null)]));
        $region = trim(implode(' ', array_filter([self::text($address['state'] ?? null), self::text($address['zip'] ?? null)])));
        $locality = implode(', ', array_filter([self::text($address['city'] ?? null), $region === '' ? null : $region]));
        $country = self::text($address['country'] ?? null);

        return array_values(array_filter([$street, $locality, $country === 'US' ? null : $country], fn (?string $line): bool => $line !== null && $line !== ''));
    }

    /**
     * An image address made absolute against the sending site's origin.
     *
     * @param  string  $url  An absolute address, or one rooted at the web root.
     * @param  Site  $site  The sending site.
     */
    private static function absolute(string $url, Site $site): string
    {
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        // The raster cache sits at the web root, so join it to the scheme and host only
        $parts = parse_url(self::text($site->absoluteUrl()) ?? '');
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return $origin.'/'.ltrim($url, '/');
    }

    /**
     * A trimmed text value, or null when it is absent, blank or not text.
     *
     * @param  mixed  $value  The value.
     */
    private static function text(mixed $value): ?string
    {
        return \is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
