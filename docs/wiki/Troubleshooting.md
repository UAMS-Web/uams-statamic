One entry per symptom, as you meet it.

- [A public form renders without fields, and DevTools shows `504 Outdated Optimize Dep`](#a-public-form-renders-without-fields-and-devtools-shows-504-outdated-optimize-dep)
- [A published news release has no PDF](#a-published-news-release-has-no-pdf)
- [Tests report as skipped in a fresh clone](#tests-report-as-skipped-in-a-fresh-clone)
- [A page is slow, and it is not clear whether the page cache served it](#a-page-is-slow-and-it-is-not-clear-whether-the-page-cache-served-it)
- [`npm ci` stops with `EBADENGINE`](#npm-ci-stops-with-ebadengine)
- [`composer install` stops because `ext-imagick` is missing](#composer-install-stops-because-ext-imagick-is-missing)
- [Pages fail with `no such table: assets_meta`](#pages-fail-with-no-such-table-assets_meta)
- [New content or asset details do not show after an update](#new-content-or-asset-details-do-not-show-after-an-update)
- [A scheduled task or a queued job did not run](#a-scheduled-task-or-a-queued-job-did-not-run)
- [A visitor reports an error page](#a-visitor-reports-an-error-page)

For anything not listed, start with the end of `storage/logs/laravel.log`, where the default `LOG_STACK=single` writes every error.

## A public form renders without fields, and DevTools shows `504 Outdated Optimize Dep`

**Cause:** Vite's cache of pre-bundled dependencies went stale while the dev server was running, so Alpine never starts. It is common after `npm ci`, after switching to a branch that changes `package-lock.json`, and after a dependency upgrade.

**Fix:** follow [`docs/runbooks/vite-stale-optimize-dep-cache.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/runbooks/vite-stale-optimize-dep-cache.md), which gives the symptoms, the cause and the fix in full.

## A published news release has no PDF

**Cause:** the headless Chrome that renders news release PDFs is not installed; the reason is logged only in `storage/logs/laravel.log`.

**Fix:** install it as the `puppeteer` step of the [installation instructions (README)](https://github.com/UAMS-Web/uams-statamic#installation-instructions) describes, then save the published entry again: saving a published `news_release` regenerates its PDF.

## Tests report as skipped in a fresh clone

**Cause:** the `content/` or `resources/forms/` submodule is empty, and the tests that need it skip rather than fail. Either the clone was made without `--recurse-submodules`, or the account that made it has no access to the private submodule repositories.

**Fix:** none is needed when the clone is not meant to have content. Otherwise, get access to the submodule repositories if the account lacks it, then run `git submodule update --init --recursive`; see [Git submodules](Git-submodules.md#a-clone-without-access-to-the-submodules).

## A page is slow, and it is not clear whether the page cache served it

**Cause:** a slow page usually missed the page cache. Whether the cache is on is set in the server's configuration, which a check without shell access cannot read.

**Check the response.** Request the public page as a guest. Use `GET` to match a page visit. The `-I` option sends a `HEAD` request, which can give a different result. In this macOS example, replace `<site>` with the host name.

```bash
curl -sS -D - -o /dev/null "https://<site>/"
```

On Windows, check the response headers for the page in the browser's Network tab. On either platform, read the `X-Page-Cache` header.

| Value | Meaning |
| --- | --- |
| `on` | The page cache served this response or the response qualifies for storage. This alone cannot tell whether the page was ready before the visit. |
| `off` | No page cache strategy is configured. |
| `bypassed` | The page cache is configured but skipped this response. This can happen for a private page, an editor preview or a signed-in visitor. |

Under the `full` strategy, a page served directly from disk never reaches the application and carries no such header. For a recently edited page, see [While structured data rebuilds](Page-request-cost.md#while-structured-data-rebuilds).

## `npm ci` stops with `EBADENGINE`

**Cause:** npm is older than 11.10.0, the lowest version `package.json` allows. Node 22 comes with an older one.

**Fix:** run `npm install -g npm@^11.10.0`, then `npm ci` again.

## `composer install` stops because `ext-imagick` is missing

**Cause:** the PHP that Composer runs on does not load the Imagick extension, which `composer.json` requires.

**Fix:** install the extension for that PHP version. [`README_Imagick.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/README_Imagick.md) has the steps for Laravel Herd on Windows.

## Pages fail with `no such table: assets_meta`

**Cause:** asset details are in a database file of their own, `storage/framework/cache/asset-metadata.sqlite`, and that file is missing or empty. The Control Panel's sign-in page can still work, so it does not show the fault.

**Fix:** where neither database has been set up, run `php artisan migrate`, then `php artisan assets:sync-from-yaml`. Where `database/database.sqlite` was copied from another checkout, `php artisan migrate` changes nothing, because that copy already records the migration as done: copy `asset-metadata.sqlite` from the same checkout too.

## New content or asset details do not show after an update

**Cause:** the submodule is still at the older commit, or the site is reading a saved copy: the Stache for content, the asset metadata database for asset details, the page cache for whole pages.

**Fix:** run these in order, and look at the page again:

1. `git submodule status`. A line that starts with `+` or `-` is a submodule that is not at the commit the site records; run `git submodule update --init --recursive`.
2. `php artisan statamic:stache:clear`
3. `php artisan assets:sync-from-yaml`
4. `php artisan statamic:static:clear`, where a page cache is on.

## A scheduled task or a queued job did not run

**Cause:** the scheduler is not running, the queue worker is not running, or the job failed.

**Fix:** check them in this order:

1. `php artisan schedule:list` shows whether the task is switched on in this environment, and when it runs next. [Scheduled tasks](Scheduled-tasks.md) names the setting for each.
2. The scheduler has to call `php artisan schedule:run` every minute, and a worker has to run; see the [production queue runbook](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/runbooks/production-queue.md).
3. `php artisan queue:failed` lists the jobs that failed, with an id. Fix the cause that `storage/logs/laravel.log` gives, then run `php artisan queue:retry <id>`.

The scheduler does not repeat a run it missed. After an outage, run `php artisan statamic:search:update --all`, because an entry whose date passed in that time can be missing from the search index.

## A visitor reports an error page

**Cause:** the heading on the page says which error it is.

| Heading | Code | What it means |
| --- | ---: | --- |
| Access restricted | 403 | The visitor may not see this page. |
| Page not found | 404 | No page or redirect has this address. |
| This page is gone | 410 | A redirect rule says the page was removed for good. |
| This page was open too long | 419 | The form was sent after its session ended. It was not received. |
| Too many requests | 429 | A limit was reached. Most limits count by network, which many visitors can share. The page says how long to wait. |
| Unavailable for legal reasons | 451 | A redirect rule says so. |
| Something went wrong | 500 | An error in the site. `storage/logs/laravel.log` has the details, and the page never shows them. |
| This site is being updated | 503 | The site is in maintenance mode. |
| This page is not available right now | 503 | One part of the site is switched off or not answering. |

**Fix:** for a 500, start with the log. A form may already have arrived before the error, so check the submissions before asking the visitor to send it again. For a 503 in maintenance mode, `php artisan up` brings the site back.

The pages are in [`resources/views/errors`](https://github.com/UAMS-Web/uams-statamic/tree/main/resources/views/errors). The 419, 429, 500 and 503 pages use no layout, database or built file, so they still show when one of those is the problem.
