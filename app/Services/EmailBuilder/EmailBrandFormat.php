<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder;

/**
 * Formats the values a campaign's brand is made of: a mailing address as footer lines,
 * and an image address made absolute against the sending site (#2341).
 */
final class EmailBrandFormat
{
    /**
     * The lines of a mailing address, as the address fieldtype stores it.
     *
     * The street and second line join on one line, then "City, ST 00000", then the
     * country code when it is not the United States. Missing parts are left out. The
     * fieldtype stores the state, province or region as `state_province_region` whatever
     * the preset; the preset's own subfield handle is read only when that is absent.
     *
     * @param  mixed  $address  The stored address: subfield handles to values.
     * @return list<string>
     */
    public static function addressLines(mixed $address): array
    {
        $address = \is_array($address) ? $address : [];
        $value = fn (string $key): ?string => self::text($address[$key] ?? null);

        // Street and second line, then "City, ST 00000", then a country other than the United States
        $street = implode(', ', array_filter([$value('street_address'), $value('address_line_2')]));
        $state = $value('state_province_region') ?? $value('state_province_region_american') ?? $value('state_province_region_canadian') ?? $value('state_province_region_international');
        $region = implode(' ', array_filter([$state, $value('postal_code')]));
        $locality = implode(', ', array_filter([$value('city'), $region]));
        $country = $value('country');

        return array_values(array_filter([$street, $locality, $country === 'US' ? null : $country]));
    }

    /**
     * An image address made absolute against the sending site's origin.
     *
     * An address that already names an http or https origin is kept. Any other is
     * joined to the scheme, host and port of the site's address, because the raster
     * cache sits at the web root.
     *
     * @param  string  $url  An absolute address, or one rooted at the web root.
     * @param  string  $siteUrl  The sending site's absolute address.
     */
    public static function absoluteUrl(string $url, string $siteUrl): string
    {
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        // Join the address to the site's scheme, host and port only
        $parts = parse_url($siteUrl);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').$port.'/'.ltrim($url, '/');
    }

    /**
     * A trimmed text value, or null when it is absent, blank or not text.
     *
     * @param  mixed  $value  The value.
     */
    public static function text(mixed $value): ?string
    {
        return \is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
