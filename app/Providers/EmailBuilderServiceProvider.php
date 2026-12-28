<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\EmailBuilder\Content\LiveWhaleEventsSource;
use App\Services\EmailBuilder\Content\NewsSource;
use App\Services\EmailBuilder\Content\PeopleSource;
use Illuminate\Support\ServiceProvider;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;

/**
 * Gives the campaign email add-on what this site lists in its content sets.
 */
final class EmailBuilderServiceProvider extends ServiceProvider
{
    /**
     * Register the site's news, people and events sources (#2429, #2427).
     *
     * They are built when the add-on first asks for its sources, so an ordinary request builds none.
     */
    public function boot(): void
    {
        $this->callAfterResolving(ContentSources::class, function (ContentSources $sources): void {
            $sources->register('email_news', $this->app->make(NewsSource::class));
            $sources->register('email_people', $this->app->make(PeopleSource::class));
            $sources->register('email_events', $this->app->make(LiveWhaleEventsSource::class));
        });
    }
}
