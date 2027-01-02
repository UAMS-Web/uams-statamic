<?php

declare(strict_types=1);

namespace App\StaticCaching;

use Illuminate\Http\Request;
use Statamic\StaticCaching\Cachers\ApplicationCacher;

/**
 * Names a cached page without the trailing slash its visitors now use
 * (UAMS-Web/uams-statamic#2861).
 *
 * Statamic builds the cached address from the request as it arrived, and clears it
 * by the address it stores for the entry, which has no slash. Left as it arrives,
 * saving an entry would not clear the page that visitors are sent.
 */
final class SlashlessApplicationCacher extends ApplicationCacher
{
    public function getUrl(Request $request): string
    {
        $target = $request->server->getString('REQUEST_URI');
        $trimmed = self::withoutSlash($target);

        if ($trimmed !== $target) {
            $request = $request->duplicate(server: array_merge($request->server->all(), ['REQUEST_URI' => $trimmed]));
        }

        $url = parent::getUrl($request);

        return \is_string($url) ? $url : '';
    }

    /**
     * @param  string  $url
     * @param  string|null  $domain
     */
    public function invalidateUrl($url, $domain = null): void
    {
        parent::invalidateUrl(self::withoutSlash($url), $domain);
    }

    /**
     * Saving an entry clears its addresses through this one.
     *
     * @param  array<int, string>  $urls
     */
    public function invalidateUrls($urls): void
    {
        parent::invalidateUrls(array_map(self::withoutSlash(...), array_values(collect($urls)->all())));
    }

    /** The address with no slash at the end of its path. A home page keeps its own. */
    private static function withoutSlash(string $url): string
    {
        $head = substr($url, 0, strcspn($url, '?#'));

        if (! str_ends_with($head, '/') || (string) parse_url($head, PHP_URL_PATH) === '/') {
            return $url;
        }

        return rtrim($head, '/').substr($url, \strlen($head));
    }
}
