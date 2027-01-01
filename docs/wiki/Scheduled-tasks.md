What the site does by itself on a timer, when, and how to switch each task off. The tasks run only where the Laravel scheduler runs: `php artisan schedule:run`, once a minute. Most of them only queue a job, so they also need a queue worker; see the [production queue runbook](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/runbooks/production-queue.md).

`php artisan schedule:list` prints the tasks an environment has, with the next run of each. It is the authority where this page and an environment differ.

## The tasks

UTC is the application's time zone (`APP_TIMEZONE`). Central is the zone the Control Panel shows (`STATAMIC_DISPLAY_TIMEZONE`). A task in UTC runs an hour earlier by the clock in winter than in summer.

| Task | When | Settings | From |
| --- | --- | --- | --- |
| Statamic's own check for dated entries whose time has come (`HandleEntrySchedule`) | every minute | `STATAMIC_HANDLE_SCHEDULED_ENTRIES` | `statamic/cms` |
| Statamic's license check (`statamic-outpost`) | every hour | none | `statamic/cms` |
| Publish and unpublish entries at their scheduled time (`ApplyScheduledPublishing`) | every 15 minutes, Central | `SCHEDULED_PUBLISHING_SCHEDULE_ENABLED`, `SCHEDULED_PUBLISHING_SCHEDULE_CRON` | `aether-publishing` |
| Update the providers of a location whose opening or closing date has passed (`RefreshProviderEligibilityForDatedLocations`) | every 15 minutes, Central | `PROVIDER_LOCATION_DATE_REFRESH_ENABLED`, `PROVIDER_LOCATION_DATE_REFRESH_CRON` | `aether-clinical` |
| Unpublish expired classified ads (`UnpublishExpiredClassifieds`) | 00:05 Central | `CLASSIFIEDS_EXPIRY_ENABLED`, `CLASSIFIEDS_EXPIRY_CRON` | `aether-classifieds` |
| Find published entries with missing fields (`cp:scan-incomplete-published-entries`) | every hour | `schedule.enabled` in the add-on's configuration | `aether-incomplete-entries` |
| Fetch PubMed citations (`pubmed:warm`) | 00:00 UTC | no switch; without `PUBMED_CONTACT_EMAIL` it looks nothing up | [`routes/console.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/routes/console.php) |
| Check the site's links (`ScanLinkHealth`) | 03:00 UTC | `LINK_HEALTH_SCAN_ENABLED`, `LINK_HEALTH_SCAN_CRON` | [`routes/console.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/routes/console.php) |
| Check links to a section of a page (`ScanLinkAnchors`) | 05:00 UTC on Sunday | `LINK_HEALTH_ANCHORS_ENABLED`, `LINK_HEALTH_ANCHORS_CRON` | [`routes/console.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/routes/console.php) |
| Fetch new Health Talk episodes (`SyncHealthTalkEpisodes`) | 04:30 UTC | `HEALTH_TALK_SYNC_ENABLED`, `HEALTH_TALK_SYNC_CRON`; an empty `HEALTH_TALK_FEED_URL` also stops it | `aether-media-embeds` |
| Compare the business categories with Google's (`gbp:check-categories --api`) | 06:00 UTC on the 1st and the 15th | no switch; needs the `GOOGLE_BUSINESS_PROFILE_*` sign-in | [`routes/console.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/routes/console.php) |
| Close business listings that have had no published entry for 14 days (`statamic:listings-management:orphans`) | 05:00 UTC | `BUSINESS_PROFILE_SYNC_ENABLED`; needs the same sign-in | `aether-listings-management` |
| Delete expired review and performance data (`listings-management:purge`) | every hour, while reviews or performance are on or such data is still stored | none | `aether-listings-management` |
| Read new reviews (`listings-management:sweep-reviews`) | every hour | `BUSINESS_PROFILE_REVIEWS_ENABLED`, off by default; needs the same sign-in | `aether-listings-management` |
| Read listing performance (`listings-management:sync-metrics`) | 06:00 UTC | `BUSINESS_PROFILE_PERFORMANCE_ENABLED`, off by default; needs the same sign-in | `aether-listings-management` |

The add-ons are the `uams-web/*` packages in [`composer.json`](https://github.com/UAMS-Web/uams-statamic/blob/main/composer.json). Each registers its own tasks, so an add-on update can add one: compare this table with `php artisan schedule:list` after an update.

After a change to a setting, run `php artisan config:cache`, and `php artisan queue:restart` so that a running worker reads it too.

## The link scans need a longer limit

The two full link scans, `ScanLinkHealth` and `ScanLinkAnchors`, may each run for five hours. The queue connection they use has to wait longer than that before it hands a job out again (`retry_after`). The default is 2,100 seconds, so a second worker would start the same scan while the first still runs.

Give the scans a connection of their own, name it in `LINK_HEALTH_QUEUE_CONNECTION`, and run a worker for it. Step 4 of the [production queue runbook](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/runbooks/production-queue.md) has the details.

## On a local copy

Nothing in the installation steps starts the scheduler, and neither does `composer dev`. To try a task, run its command, or `php artisan schedule:test` and choose it from the list. With `QUEUE_CONNECTION=sync`, as `.env.example` sets it, the job runs at once.

## When a task did not run

See [A scheduled task or a queued job did not run](Troubleshooting.md#a-scheduled-task-or-a-queued-job-did-not-run).
