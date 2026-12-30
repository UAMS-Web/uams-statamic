<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Scheduled scan
    |--------------------------------------------------------------------------
    |
    | The recurring full scan registered in `routes/console.php` (UAMS-Web/uams-statamic-archive#1772). A cron
    | expression rather than a named frequency, because the useful knob here is
    | "when, exactly" — a scan issues outbound requests to every external host in
    | the estate, and the time of day it does that is an operational choice.
    |
    | `enabled` exists so an environment can carry the code without the schedule.
    | A deploy to somewhere without a queue worker should be able to ship this
    | slice and turn the recurring scan on separately (UAMS-Web/uams-statamic-archive#2297).
    |
    */

    'schedule' => [
        'enabled' => (bool) env('LINK_HEALTH_SCAN_ENABLED', true),
        'cron' => (string) env('LINK_HEALTH_SCAN_CRON', '0 3 * * *'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue connection
    |--------------------------------------------------------------------------
    |
    | The connection from `config/queue.php` that the nightly scan and the scan
    | for page sections run on. Unset, they use the default one. A scan may run
    | for five hours, and the connection's `retry_after` has to be longer than
    | that, or a second worker takes the same scan up. A connection of its own
    | keeps every other job from waiting that long after a crash (#2532).
    |
    */

    'queue_connection' => env('LINK_HEALTH_QUEUE_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | On-publish scan
    |--------------------------------------------------------------------------
    |
    | The narrow scan of one entry's links when it is published. `debounce` is
    | the window within which repeated saves of the SAME entry coalesce into one
    | scan: the normal editing rhythm is save-read-save, and a scan per save
    | would issue outbound requests at the speed someone presses a button. The
    | scan starts when the window ends, so it reads the last save in it.
    |
    | A process that writes many entries with no editor in front of them can mark
    | itself as a bulk write, and no save it makes starts this scan (#2216):
    |
    |     Context::addHidden('bulk_write', true);
    |     Context::forgetHidden('bulk_write'); // when the write ends
    |
    | Only the value `true` counts. Laravel hands the mark on to any job queued
    | while it is set, so saves made by those jobs are skipped as well. The
    | links are still read by the recurring scan above, or by running
    | `php artisan link-health:scan` once the write has finished.
    |
    */

    'on_publish' => [
        'enabled' => (bool) env('LINK_HEALTH_SCAN_ON_PUBLISH', true),
        'debounce_seconds' => (int) env('LINK_HEALTH_SCAN_DEBOUNCE', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | User-Agent contact
    |--------------------------------------------------------------------------
    |
    | The contact the link checker's User-Agent names (#2258). Wikimedia's
    | user-agent policy refuses an automated client that sends only its HTTP
    | library's default agent, so every Wikidata and Wikipedia link read as
    | broken until the checker identified itself. A URL or an email address;
    | the agent itself is built in `ExternalProber::userAgent()`.
    |
    */

    'user_agent_contact' => (string) env('LINK_HEALTH_CONTACT', 'https://github.com/UAMS-Web/uams-statamic'),

    /*
    |--------------------------------------------------------------------------
    | Intranet hosts
    |--------------------------------------------------------------------------
    |
    | Exact host names the link checker may fetch even though they resolve to a
    | private address (UAMS-Web/uams-statamic-archive#1768). `inside.uams.edu` resolves to RFC1918 space on the
    | UAMS network, which is where production runs the scan, and the outbound
    | guard would otherwise refuse it and report every link to it as broken.
    |
    | This is a REACHABILITY list, kept apart from `config/first_party.php`,
    | which is about OWNERSHIP: `inside.uams.edu` is first-party either way.
    | Exact names only — no wildcards, no subdomains, no IP addresses — and only
    | the link checker reads it; every other outbound fetch keeps the guard as
    | strict as ever. A listed host the scan cannot reach is reported
    | `unverifiable`, never broken.
    |
    | Comma-separated in the environment. Set it empty to list nothing.
    |
    */

    'intranet_hosts' => array_values(array_filter(
        array_map(trim(...), explode(',', (string) env('LINK_HEALTH_INTRANET_HOSTS', 'inside.uams.edu'))),
        static fn (string $host): bool => $host !== '',
    )),

    /*
    |--------------------------------------------------------------------------
    | Redirected links
    |--------------------------------------------------------------------------
    |
    | A link that works only because its address redirects is reported as
    | `redirected`, with the address it ends at (#172). A redirect that changes
    | nothing but a trailing slash, `http` to `https`, or a `www` prefix is
    | stored as `cosmetic`, so a report can set it apart. Set `report_cosmetic`
    | to false to record such a link as healthy instead; where it ended is
    | still stored.
    |
    */

    'redirects' => [
        'report_cosmetic' => (bool) env('LINK_HEALTH_REPORT_COSMETIC_REDIRECTS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboard widget
    |--------------------------------------------------------------------------
    |
    | The Control Panel widget shows the broken links of the selected site, from
    | the last full scan (#175). `cache_ttl` is how many seconds one user's view
    | of one site is kept; a new scan is shown at once whatever it is. After
    | `stale_after_days` without a finished scan the widget says that its counts
    | may be wrong, so set it above the days between two scheduled scans.
    |
    */

    'widget' => [
        'cache_ttl' => (int) env('LINK_HEALTH_WIDGET_CACHE_TTL', 300),
        'stale_after_days' => (int) env('LINK_HEALTH_WIDGET_STALE_AFTER_DAYS', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Links to a section of a page
    |--------------------------------------------------------------------------
    |
    | A link such as `/admissions#deadlines` is broken for its reader when the
    | page has no `deadlines` section, though the page itself answers (#176).
    | Finding that out means reading the whole page, so it is a scan of its own,
    | `php artisan link-health:scan --anchors`, with its own schedule here. The
    | scan above never reads a page, and switching this one off leaves it alone.
    |
    | `#` and `#top` are never looked for. `special_fragments` lists the others
    | a page's own scripts read, with `*` for any text; the defaults are the
    | usual forms of a client-side route. Comma-separated in the environment.
    |
    | A section that a script adds after the page loads is not in the HTML the
    | scan reads, so it is reported as missing. List its name here to stop that.
    |
    */

    'anchors' => [
        'enabled' => (bool) env('LINK_HEALTH_ANCHORS_ENABLED', true),
        'cron' => (string) env('LINK_HEALTH_ANCHORS_CRON', '0 5 * * 0'),
        'special_fragments' => array_values(array_filter(
            array_map(trim(...), explode(',', (string) env('LINK_HEALTH_SPECIAL_FRAGMENTS', '!*,/*'))),
            static fn (string $fragment): bool => $fragment !== '',
        )),
    ],

];
