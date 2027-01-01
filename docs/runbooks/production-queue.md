# Runbook: production queue connection (don't ship `sync`)

[`.env.example`](../../.env.example) ships `QUEUE_CONNECTION=sync`, which runs every queued job **inline** in the process that dispatched it. That is fine for local development, but in production it turns background work into blocking work: a job dispatched during a web request blocks the response, and a job dispatched from the scheduler blocks the scheduled run. Production must use a real queue driver with workers.

## Symptoms (when left on `sync` in production)

- Saving a form submission stalls until the notification email finishes sending (the mailer round-trip happens inside the request).
- The `pubmed:warm` scheduled command runs the whole NCBI warm inline (one HTTP call + pacing sleep per PMID), so a slow batch holds the scheduler — and any one PMID's failure, absent isolation, would abort the rest (the [`WarmPubMedSummaries`](../../app/Jobs/WarmPubMedSummaries.php) job isolates per PMID for exactly this reason).
- **Scan now** in the Link Health utility runs the scan of every site inside the request.
- A campaign email with a send time cannot be sent: `aether-email-builder` refuses it on a queue that cannot hold a job until then, and `sync` cannot. SQS holds a job for 15 minutes at most, and a FIFO queue not at all, so a later send time needs `database` or `redis`.
- On a real queue without a running worker, a campaign is accepted and waits. It goes out, however late, as soon as a worker starts, if the rules still allow it. Cancel one that is out of date before starting a worker.
- Static-cache warming (`STATAMIC_STATIC_WARM_QUEUE*`) and search-index updates serialize into whatever triggered them.

**A worker does not help with one slow save.** Saving a published news release builds its PDF with a headless browser inside the request, whatever the queue driver. The `uams-web/aether-posts` add-on does this in its `GenerateNewsReleasePdf` listener, which is not a queued job.

## Fix: a real driver + running workers

1. **Pick a driver.** Set `QUEUE_CONNECTION` to `database`, `redis`, or a managed queue (SQS, Laravel Cloud queues). `redis` is preferred where available; `database` is the simplest zero-extra-infra option (run `php artisan migrate` once; the migration that creates the `jobs` table is already in the repository).
2. **Run workers.** A driver alone does nothing until a worker consumes the queue. Run `php artisan queue:work` (or Horizon for redis) under a process supervisor (systemd, supervisord, or the platform's worker process type) so it restarts on exit and on deploys. Size worker count/timeout for the heaviest jobs — PubMed warming and the two link scans are the long poles. The weekly scan for page sections (`ScanLinkAnchors`) reads a whole page for each address it checks, so it usually runs longer than the nightly one.
3. **Allow for the longest job.** Three limits work together:
   - **A job's own limit** (`$timeout`) decides how long that job may run. It takes the place of the worker's `--timeout` for that job. The nightly link scan and the weekly scan for page sections each set five hours (18,000 seconds).
   - **The worker's `--timeout`**, 60 seconds by default, applies to every job that sets no limit.
   - **The connection's `retry_after`** (`DB_QUEUE_RETRY_AFTER` or `REDIS_QUEUE_RETRY_AFTER`, 2,100 seconds by default) has to be longer than both. Past it, a second worker takes the same job up while the first still runs.

   A worker tries a job once by default (`--tries=1`). A job that is stopped is then failed and is not run again. A scan that reaches its limit is not tried again, whatever `--tries` says.
4. **Set up the link scans.** Their five hours are longer than the default `retry_after`. Add a connection to `config/queue.php` that is a copy of the one in use, with its own `queue` name and a `retry_after` above 18,000. Name it in `LINK_HEALTH_QUEUE_CONNECTION`, and run a worker for it: `php artisan queue:work <connection>`. Every other job keeps the shorter `retry_after`. Time the first full run of each scan, because none has been timed on a server. A scan that is stopped stores nothing, and leaves an error in the log that names the limit.
5. **Run the scheduler.** The site's timed tasks, which [Scheduled tasks](../wiki/Scheduled-tasks.md) lists, only fire if the Laravel scheduler runs — ensure `php artisan schedule:run` is wired to cron (or the platform scheduler) every minute. Workers are what then process the jobs the scheduler/requests enqueue.
6. **Verify.** After deploy, dispatch or wait for a queued job and confirm it runs off-request: `php artisan queue:work --once` drains one job; `php artisan queue:failed` should stay empty. A request that enqueues work should return immediately rather than blocking on the job.

## Why local stays `sync`

Local development keeps `QUEUE_CONNECTION=sync` so there is nothing extra to run — jobs execute inline and are easy to debug. The comment on that line in [`.env.example`](../../.env.example) points here so the production expectation is not lost.
