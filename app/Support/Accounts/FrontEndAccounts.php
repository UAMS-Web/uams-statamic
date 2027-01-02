<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteObject;

/**
 * Tells which sites have front-end accounts (`front_end_accounts.sites`,
 * UAMS-Web/uams-statamic#2947). A site has none unless it is named there.
 */
final class FrontEndAccounts
{
    /** Whether the site the current request is for has accounts. */
    public static function onCurrentSite(): bool
    {
        /** @var SiteObject $site */
        $site = Site::current();

        return in_array($site->handle(), self::sites(), true);
    }

    /**
     * Whether any site has accounts.
     *
     * Statamic's own account addresses (`/!/auth/...`) are shared by every site and
     * name none, so they are open while at least one site has accounts.
     */
    public static function onAnySite(): bool
    {
        return self::sites() !== [];
    }

    /**
     * The handles of the sites that have accounts.
     *
     * @return array<array-key, mixed>
     */
    private static function sites(): array
    {
        return config()->array('front_end_accounts.sites');
    }
}
