<?php

declare(strict_types=1);

use App\Jobs\ScanLinkAnchors;
use App\Jobs\ScanLinkHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Warm the PubMed E-summary cache out of band so the request-time
// research_publication_select computed field reads cache-only (UAMS-Web/uams-statamic-archive#865).
Schedule::command('pubmed:warm')->daily();

// Compare the Google Business Profile category taxonomy with the Business Information API
// (UAMS-Web/uams-statamic-archive#2617), so nobody has to remember the check (UAMS-Web/uams-statamic-archive#2091). Twice a month rather than once:
// the dashboard widget flags a check overdue after 30 days, which a run on the 1st would
// trip for a day before each run that follows a 31-day month. A failed fetch is logged and
// leaves the last good check in place, so a lasting failure surfaces as that flag.
Schedule::command('gbp:check-categories --api')
    ->twiceMonthly(1, 15, '06:00')
    ->withoutOverlapping()
    ->runInBackground();

// Scan content links on a recurring schedule (UAMS-Web/uams-statamic-archive#1772). `Schedule::job()` rather than
// `Schedule::command()` so the scan is dispatched and the scheduler process is not held
// for the length of an estate-wide crawl — AC1's "dispatches rather than running inline".
//
// The cadence is a cron expression in `config/link_health.php` rather than `->daily()`,
// because a scan issues outbound requests to every external host in the estate and the
// hour it does that is an operational choice rather than a code one.
if (config('link_health.schedule.enabled')) {
    Schedule::job(new ScanLinkHealth)->cron((string) config('link_health.schedule.cron'));
}

// Look for the sections that links name, on a schedule and switch of its own because it reads
// whole pages (#176)
if (config('link_health.anchors.enabled')) {
    Schedule::job(new ScanLinkAnchors)->cron((string) config('link_health.anchors.cron'));
}

// Publishing and unpublishing on `publish_at` / `unpublish_at` is scheduled by
// `uams-web/aether-publishing`, for `people` and `pages` (#2003).

// The UAMS Health Talk episode sync (UAMS-Web/uams-statamic-archive#1803) is scheduled by
// `uams-web/aether-media-embeds`, from the same `uams_health_talk.schedule` settings (#2325).
