<?php

declare(strict_types=1);

namespace App\Support;

use Statamic\Facades\URL;

/**
 * Adds the trailing slash WordPress prints to an address on its way out
 * (UAMS-Web/uams-statamic#2861).
 *
 * The page is changed, not Statamic's setting: with that on while a page is
 * built, the `children` tag, breadcrumbs and other lookups by the current
 * address find nothing, because stored addresses have no slash.
 */
final class TrailingSlash
{
    /** An opening tag, with quoted attribute values read whole. */
    private const string TAG = '/<(?:a|area|link|meta)\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i';

    /**
     * The address with a trailing slash, when it is a page of this application.
     * Files, actions, the control panel, relative and external links are kept.
     */
    public static function address(string $url): string
    {
        $head = substr($url, 0, strcspn($url, '?#'));
        $absolute = preg_match('#^https?://#i', $head) === 1;

        if (! $absolute && (! str_starts_with($head, '/') || str_starts_with($head, '//'))) {
            return $url;
        }

        if (str_ends_with($head, '/') || ($absolute && URL::isExternalToApplication($head))) {
            return $url;
        }

        $path = (string) parse_url($head, PHP_URL_PATH);
        $controlPanel = '/'.trim(config()->string('statamic.cp.route', 'cp'), '/');

        if (
            str_contains(basename($path), '.')
            || str_contains($path, '/!/')
            || $path === $controlPanel
            || str_starts_with($path, $controlPanel.'/')
        ) {
            return $url;
        }

        return $head.'/'.substr($url, strlen($head));
    }

    /**
     * The page with the slash on its links, its canonical, previous and next
     * addresses and `og:url`.
     */
    public static function page(string $html): string
    {
        return preg_replace_callback(self::TAG, function (array $match): string {
            $tag = $match[0];
            $name = strtolower(substr($tag, 1, 4));

            if ($name === 'link') {
                return preg_match('/\srel\s*=\s*["\'](?:canonical|next|prev)["\']/i', $tag) === 1
                    ? self::attribute($tag, 'href')
                    : $tag;
            }

            if ($name === 'meta') {
                return preg_match('/\sproperty\s*=\s*["\']og:url["\']/i', $tag) === 1
                    ? self::attribute($tag, 'content')
                    : $tag;
            }

            return self::link($tag);
        }, $html) ?? $html;
    }

    /** A breadcrumb link names its target twice: `itemid` follows `href` when they match. */
    private static function link(string $tag): string
    {
        if (preg_match('/\shref\s*=\s*(["\'])(.*?)\1/is', $tag, $href) === 1
            && preg_match('/\sitemid\s*=\s*(["\'])(.*?)\1/is', $tag, $item) === 1
            && $href[2] === $item[2]) {
            $tag = self::attribute($tag, 'itemid');
        }

        return self::attribute($tag, 'href');
    }

    private static function attribute(string $tag, string $attribute): string
    {
        return preg_replace_callback(
            '/(\s'.$attribute.'\s*=\s*)(["\'])(.*?)\2/is',
            fn (array $match): string => $match[1].$match[2].self::address($match[3]).$match[2],
            $tag,
            1,
        ) ?? $tag;
    }
}
