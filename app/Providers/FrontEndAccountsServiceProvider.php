<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Accounts\FrontEndAccounts;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * Keeps the account pages from opening on a site without front-end accounts
 * (UAMS-Web/uams-statamic#2947).
 *
 * An entry chooses one of these templates by name, so its address is not known here.
 */
final class FrontEndAccountsServiceProvider extends ServiceProvider
{
    /**
     * The account pages of `aether-frontend-users`.
     */
    private const array PAGES = [
        'pages/account_login',
        'pages/account_register',
        'pages/account_profile',
        'pages/account_forgot_password',
    ];

    /** Answer "not found" when one of the pages is rendered, except in an editor's live preview. */
    public function boot(): void
    {
        View::composer(self::PAGES, function (): void {
            abort_unless(FrontEndAccounts::onCurrentSite() || request()->isLivePreview(), 404);
        });
    }
}
