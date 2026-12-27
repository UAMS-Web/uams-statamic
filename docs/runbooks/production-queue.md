# Runbook: production queue connection (don't ship `sync`)

[`.env.example`](../../.env.example) ships `QUEUE_CONNECTION=sync`, which runs every queued job **inline** in the process that dispatched it. That is fine for local development, but in production it turns background work into blocking work: a job dispatched during a web request blocks the response, and a job dispatched from the scheduler blocks the scheduled run. Production must use a real queue driver with workers.

## Symptoms (when left on `sync` in production)

- Saving a form submission stalls until the notification email finishes sending (the mailer round-trip happens inside the request).
- The `pubmed:warm` scheduled command runs the whole NCBI warm inline (one HTTP call + pacing sleep per PMID), so a slow batch holds the scheduler — and any one PMID's failure, absent isolation, would abort the rest (the [`WarmPubMedSummaries`](../../app/Jobs/WarmPubMedSummaries.php) job isolates per PMID for exactly this reason).
- **Scan now** in the Link Health utility runs the scan of every site inside the request.
- A campaign email with a send time cannot be sent: `aether-email-builder` refuses it on a queue that cannot hold a job until then, and `sync` cannot. Without a running worker, a scheduled campaign is accepted and never goes out.
- Static-cache warming (`STATAMIC_STATIC_WARM_QUEUE*`) and search-index updates serialize into whatever triggered them.

**A worker does not help with one slow save.** Saving a published news release builds its PDF with a headless browser inside the request, whatever the queue driver. The `uams-web/aether-posts` add-on does this in its `GenerateNewsReleasePdf` listener, which is not a queued job.

## Fix: a real driver + running workers

1. **Pick a driver.** Set `QUEUE_CONNECTION` to `database`, `redis`, or a managed queue (SQS, Laravel Cloud queues). `redis` is preferred where available; `database` is the simplest zero-extra-infra option (run `php artisan migrate` once; the migration that creates the `jobs` table is already in the repository).
2. **Run workers.** A driver alone does nothing until a worker consumes the queue. Run `php artisan queue:work` (or Horizon for redis) under a process supervisor (systemd, supervisord, or the platform's worker process type) so it restarts on exit and on deploys. Size worker count/timeout for the heaviest jobs — PubMed warming and the two link scans are the long poles. The weekly scan for page sections (`ScanLinkAnchors`) reads a whole page for each address it checks, so it usually runs longer than the nightly one.
3. **Allow for the longest job.** Set the connection's `retry_after` (`DB_QUEUE_RETRY_AFTER` or `REDIS_QUEUE_RETRY_AFTER`, 2,100 seconds by default) longer than the longest job, and the worker's `--timeout` longer than that job but shorter than `retry_after`. The weekly scan for page sections is likely the longest, then the nightly scan of every site. Past `retry_after`, a second worker takes the same job up while the first still runs, so a scan could run twice.
4. **Run the scheduler.** `pubmed:warm`, the two link scans, the Google Business Profile category check and scheduled publishing only fire if the Laravel scheduler runs — ensure `php artisan schedule:run` is wired to cron (or the platform scheduler) every minute. Workers are what then process the jobs the scheduler/requests enqueue.
5. **Verify.** After deploy, dispatch or wait for a queued job and confirm it runs off-request: `php artisan queue:work --once` drains one job; `php artisan queue:failed` should stay empty. A request that enqueues work should return immediately rather than blocking on the job.

## Why local stays `sync`

Local development keeps `QUEUE_CONNECTION=sync` so there is nothing extra to run — jobs execute inline and are easy to debug. The comment on that line in [`.env.example`](../../.env.example) points here so the production expectation is not lost.
