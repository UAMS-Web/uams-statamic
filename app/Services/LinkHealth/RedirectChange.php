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
     * @param  string  $final  The address the redirects ended at. One with no host is on the
     *                         original's.
     * @return self|null The kind of change, or null for none.
     */
    public static function between(string $original, string $final): ?self
    {
        $from = self::parts($original);
        $to = self::parts($final);

        if (! isset($to['host'])) {
            $to = [...array_intersect_key($from, array_flip(['scheme', 'host', 'port'])), ...$to];
        }

        $before = self::normalized($from);
        $after = self::normalized($to);

        if ($before === $after) {
            return null;
        }

        // Losing HTTPS is not tidying, so only the upgrade is cosmetic
        if ($before['scheme'] === 'https' && $after['scheme'] === 'http') {
            return self::Substantive;
        }

        return self::tidied($before) === self::tidied($after)
            ? self::Cosmetic
            : self::Substantive;
    }

    /**
     * An address in its parts. One PHP cannot parse is a path as written.
     *
     * @param  string  $url  The address.
     * @return array<string, int|string> The parts it has.
     */
    private static function parts(string $url): array
    {
        $parts = parse_url($url);

        return $parts === false ? ['path' => $url] : $parts;
    }

    /**
     * An address written one way, so two spellings of the same one are equal.
     *
     * @param  array<string, int|string>  $parts  The address in its parts.
     * @return array{scheme: string, host: string, port: int|string|null, path: string, query: string, fragment: string}
     */
    private static function normalized(array $parts): array
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? null));
        $port = $parts['port'] ?? null;
        $path = self::encoded((string) ($parts['path'] ?? null));

        return [
            'scheme' => $scheme,
            'host' => strtolower((string) ($parts['host'] ?? null)),
            // A default port written out is the same address, and the default differs by scheme
            'port' => $port === ($scheme === 'https' ? 443 : 80) ? null : $port,
            'path' => $path === '' ? '/' : $path,
            'query' => self::encoded((string) ($parts['query'] ?? null)),
            'fragment' => self::encoded((string) ($parts['fragment'] ?? null)),
        ];
    }

    /**
     * Text of an address with each character a URL cannot hold percent-encoded.
     *
     * A link is stored as an editor typed it, and a redirect answers with it encoded. Text that is
     * already encoded stays so: `%2F` in a path, or `%26` in a query, is not the character itself.
     *
     * @param  string  $text  A path, query or fragment.
     * @return string The text, encoded.
     */
    private static function encoded(string $text): string
    {
        // Equivalent: the result is null only for a PCRE error, which this pattern cannot raise.
        // @pest-mutate-ignore: RemoveStringCast
        return (string) preg_replace_callback(
            '/%[0-9a-f]{2}|[^!-~]|["<>\\\\^`{|}]/i',
            static fn (array $match): string => \strlen($match[0]) === 3 ? strtoupper($match[0]) : rawurlencode($match[0]),
            $text,
        );
    }

    /**
     * An address without what a host changes when it only tidies it.
     *
     * @param  array{scheme: string, host: string, port: int|string|null, path: string, query: string, fragment: string}  $address  The address, normalized.
     * @return list<int|string|null> What is left of it.
     */
    private static function tidied(array $address): array
    {
        return [
            preg_replace('/^www\./', '', $address['host']),
            $address['port'],
            rtrim($address['path'], '/'),
            $address['query'],
            $address['fragment'],
        ];
    }
}
