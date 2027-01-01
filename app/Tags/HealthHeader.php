<?php

declare(strict_types=1);

namespace App\Tags;

use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteObject;
use Statamic\Tags\Tags;

/**
 * The {{ health_header }} tag: whether the current site carries the health site's
 * header, which has no "Log in" link and no visible "ER" label
 * (UAMS-Web/uams-statamic#2862). Those are the sites served under `/health/`.
 */
class HealthHeader extends Tags
{
    /** Whether the current site is served under `/health/`. */
    public function index(): bool
    {
        /** @var SiteObject $site */
        $site = Site::current();

        /** @var string $url */
        $url = $site->url();

        return str_starts_with(rtrim((string) parse_url($url, PHP_URL_PATH), '/').'/', '/health/');
    }
}
