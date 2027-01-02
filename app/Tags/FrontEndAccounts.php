<?php

declare(strict_types=1);

namespace App\Tags;

use App\Support\Accounts\FrontEndAccounts as Accounts;
use Statamic\Tags\Tags;

/**
 * The {{ front_end_accounts }} tag: whether the current site has front-end accounts
 * (`front_end_accounts.sites`, UAMS-Web/uams-statamic#2947).
 */
class FrontEndAccounts extends Tags
{
    /** Whether the current site has accounts. */
    public function index(): bool
    {
        return Accounts::onCurrentSite();
    }
}
