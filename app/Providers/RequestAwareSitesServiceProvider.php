<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Statamic\RequestAwareSites;
use Illuminate\Support\ServiceProvider;
use Statamic\Sites\Sites;

class RequestAwareSitesServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(Sites::class, RequestAwareSites::class);
    }
}
