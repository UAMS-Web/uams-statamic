<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * What a redirect changed between the address a link carries and the one it ended at
 * (UAMS-Web/uams-statamic#172).
 *
 * The two kinds ask different things of an editor. A substantive change means the target moved and
 * the link should be repointed. A cosmetic one is a host tidying the same address, and a host
 * that turns on HTTPS can produce thousands of them at once.
 */
enum RedirectChange: string
{
    /**
     * The same address apart from a trailing slash, an upgrade from `http` to `https`, or a `www`
     * prefix.
     */
    case Cosmetic = 'cosmetic';

    /** A different address. */
    case Substantive = 'substantive';

    /**
     * What changed between two addresses, or null when a redirect came back to where it started.
     *
     * A host that sets a cookie and redirects to the same page ends at the original address, so
     * there is nowhere to repoint the link.
     *
     * @param  string  $original  The address requested first.
     * @param  string  $final  The address the redirects ended at.
     * @return self|null The kind of change, or null for none.
     */
    public static function between(string $original, string $final): ?self
    {
        if ($original === $final) {
            return null;
        }

        // Losing HTTPS is not tidying, so only the upgrade is cosmetic
        if (self::scheme($original) === 'https' && self::scheme($final) === 'http') {
            return self::Substantive;
        }

        return self::comparable($original) === self::comparable($final)
            ? self::Cosmetic
            : self::Substantive;
    }

    /**
     * An address reduced to what is left once every cosmetic difference is removed.
     *
     * @param  string  $url  The address.
     * @return array<string, int|string|null> Its host, port, path, query and fragment.
     */
    private static function comparable(string $url): array
    {
        $parts = parse_url($url);

        // An address PHP cannot parse is compared as written
        if ($parts === false) {
            return ['path' => $url];
        }

        $port = $parts['port'] ?? null;
        $defaultPort = self::scheme($url) === 'https' ? 443 : 80;

        return [
            'host' => preg_replace('/^www\./', '', strtolower($parts['host'] ?? '')),
            // A default port written out is the same address, and the default differs by scheme
            'port' => $port === $defaultPort ? null : $port,
            // A link is stored as an editor typed it, and a redirect answers with it encoded
            'path' => rtrim(rawurldecode($parts['path'] ?? ''), '/'),
            'query' => rawurldecode($parts['query'] ?? ''),
            'fragment' => $parts['fragment'] ?? '',
        ];
    }

    /**
     * An address's scheme in lower case, or an empty string when it has none.
     *
     * @param  string  $url  The address.
     * @return string The scheme.
     */
    private static function scheme(string $url): string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return \is_string($scheme) ? strtolower($scheme) : '';
    }
}
