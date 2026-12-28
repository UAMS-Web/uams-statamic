<!-- cspell:ignore Excimer cachegrind KCachegrind QCacheGrind -->

What a page request costs when the static page cache does not answer it, where that time goes, and what was checked and ruled out. Every figure here was measured; the conditions follow each one, because the numbers change with the machine and the content.

## Which pages are ready before a visit

The [test server workflow](Deploying.md#check-the-database-and-homepages) runs `php artisan schema-templates:warm-json-ld-cache` after clearing the page cache. Aether Schema follows a homepage in the site tree to its entry. The main site and UAMS Health should produce three requests, one each for `/`, `/health` and `/health/`. Statamic can store the two Health addresses separately. Saving the Health homepage clears both copies.

**Warning. A successful request does not prove that the page was saved.** The access log shows which paths the server handled. Even the workflow's own homepage check can fill an empty cache and hide a missed warmup.

1. In the Control Panel's **JSON-LD cache** utility, check **Last warm**, **URLs requested** and **Failures**. A skipped homepage does not count as a failed request.
2. Check the access log for `/`, `/health` and `/health/` during the warmup. Other pages can contribute to the same total.
3. To check what is ready before the first visit with the `half` strategy, run an isolated rehearsal. Start with an empty page cache and run the warmup alone. Before any other request, use Statamic's `hasCachedPage()` with a request object for each full URL. This reads the cache without visiting the page.
4. **Verify each saved page before checking the next address.** If `hasCachedPage()` returns `true`, call `getCachedPage()` on the same cache with the same request. Require a `status` of `200`. In `content`, look for a heading or phrase that appears only on the expected homepage. Ignore shared menus and footers.
   - `/` must show the main UAMS homepage.
   - `/health` and `/health/` must each show the UAMS Health homepage.

All three addresses must pass. A `false` lookup means the page is missing from the cache. Mark unchecked addresses as unverified. If a check fails, review the cache settings and make sure the homepage is published, public and in the configured collection, with no redirect. See the [Aether Schema reference](https://github.com/UAMS-Web/aether-schema/wiki/Reference).

## While structured data rebuilds

With the `half` cache strategy, the main site can reuse freshly rendered HTML for up to 25 seconds while the page's JSON-LD rebuilds. This applies to four exact paths.

- `/`
- `/about`
- `/about/vision-mission-core-values`
- `/people/cam-patterson`

Only guest `GET` requests for HTML qualify. Requests with cookies, a query string or an authorization header skip the shortcut. A valid editor preview gets its own page whether the token comes from the URL or the `X-Statamic-Token` header. A guest can see the updated text during a rebuild even when the [page cache header](Troubleshooting.md#a-page-is-slow-and-it-is-not-clear-whether-the-page-cache-served-it) says `bypassed`.

The timings below are earlier measurements. They do not measure this shortcut.

## Where a homepage miss spends its time

Measured locally on the homepage, one request per fresh PHP process through `Kernel::handle()`, on Windows 11 with Herd PHP 8.4.27 CLI and OPcache, `statamic/cms` v6.43.2, with `php artisan route:cache`, `APP_DEBUG=false`, `STATAMIC_STACHE_WATCHER=false`, the Stache warm and each page's JSON-LD already saved ([#2128](https://github.com/UAMS-Web/uams-statamic/issues/2128), [#2145](https://github.com/UAMS-Web/uams-statamic/issues/2145)). An ordinary miss took about 3.1 s.

| Part | Time | How it was measured |
| --- | --- | --- |
| Boot, routing and view setup, before any template runs | about 1.24 s | landing template and layout both replaced by one character |
| Landing template | 0.8 to 1.0 s | template replaced, layout unchanged |
| Page-builder blocks, inside the landing template | 0.65 to 0.9 s | the page-builder loop removed |
| Layout | 0.6 to 1.0 s | layout reduced to `{{ template_content }}` |
| Header, almost all of it the main navigation | about 0.3 s | header partial removed |
| Footer | about 0.3 s | footer partial removed |
| `{{ schema_ld_json }}` output from the saved copy | about 0.2 s | that tag removed |
| `<head>` contents | nothing measurable | `<head>` emptied |

Each part was measured by removing it and timing the request again, 3 to 7 times per arm, against unedited runs at the start and end of each batch. The spread between runs was 0.2 to 0.4 s, so nothing smaller than about 0.2 s is resolved, and no single page-builder block could be told apart from the others.

## The JSON-LD cache matters most

With no saved copy of a page's JSON-LD, the request builds it while the visitor waits: 35.3 s for the first homepage request against 5.5 s for the next ([#2128](https://github.com/UAMS-Web/uams-statamic/issues/2128)). The deploy scripts rebuild those copies; see [Deploying](Deploying.md).

## The main navigation is built once per request

The desktop and mobile menus each call `{{ nav }}` with the same parameters. `statamic/cms` v6.43.2 keeps a built navigation tree for the rest of the request, keyed by the tag's handle, site, parameters and the tree's contents, so the second call reuses the first one's tree: after one homepage request, each tree key had been built once. Removing the mobile menu, which renders second, saved at most 0.13 s, with its median inside the spread of unedited runs. Building the tree once for both menus would save nothing measurable, so it is not planned ([#2149](https://github.com/UAMS-Web/uams-statamic/issues/2149)).

## The header looks its subsection up once per request

The brand, the desktop menu and the mobile menu each ask which subsection the page belongs to. The first answer is kept for the rest of the request, for its page and site. Before that, the three lookups took 250 ms on one person's profile; a trial that reused the answer brought the median render from 2.331 s to 2.114 s over six rounds, on Linux with PHP 8.4.29, `statamic/cms` v6.43.2 and page caching off ([#2273](https://github.com/UAMS-Web/uams-statamic/issues/2273)).

## The Antlers tracer cannot attribute render time

Statamic's Antlers tracer (`RuntimeTracerContract`, registered through `statamic.antlers.tracers`) does not send an exit for every enter. On one homepage request with `statamic/cms` v6.43.2:

| Node class | Enters | Exits |
| --- | ---: | ---: |
| `AntlersNode` | 2,046 | 1,594 |
| `ConditionNode` | 259 | 91 |
| `RecursiveNode` | 10 | 68 |

Summing self time on exit therefore drops time, and pairing enters with exits by node instead counts some time twice (4,450 ms of a 1,991 ms render). Per-template and per-tag figures from the tracer are not reliable; measure by removing parts of the templates, or as described in [Profiling a request](#profiling-a-request).

## Time per page-builder block and region

Measured on the homepage by replacing the `partial` and `schema_ld_json` tags with subclasses that time each call, with no profiler loaded, median of 7 requests ([#2150](https://github.com/UAMS-Web/uams-statamic/issues/2150)). Times include nested partials. The machine was busier than for the table above (about 4.6 s per request), so compare these rows with each other.

| Region | Median | What fills it |
| --- | ---: | --- |
| `uamsweb_block_action_bar` | 154 ms | parsing the first page-builder templates, Select preset options |
| first `uamsweb_block_image_side_by_side` | 285 ms | the once-per-request config field lists for Assets and Entries, which build 3,593 query scopes ([#2152](https://github.com/UAMS-Web/uams-statamic/issues/2152)) |
| second and third `uamsweb_block_image_side_by_side` | 59 and 70 ms | Radio preset options |
| `uamsweb_block_news` | 314 ms | about 40% is a query that reads the selected category's id ([aether-posts#198](https://github.com/UAMS-Web/aether-posts/issues/198)) |
| `uamsweb_block_link_list` | 98 ms | |
| `layout/navigation/subpages/subpages` | 78 ms | |
| `layout/footer/footer` | 318 ms | template parsing, and referenced fields that rebuild their whole fieldset ([patches-statamic-cms#78](https://github.com/UAMS-Web/patches-statamic-cms/issues/78)) |
| `{{ schema_ld_json }}` from its saved copy | 13 ms | |

Two costs span every region. Radio and Select fields rebuild every preset option list, including 250 countries, each time they read their options: about 85 ms per request ([aether-fieldtypes#332](https://github.com/UAMS-Web/aether-fieldtypes/issues/332)). Referenced fields (`field: fieldset.handle`) build their whole fieldset on each lookup: 986 lookups take 120 to 162 ms per request ([patches-statamic-cms#78](https://github.com/UAMS-Web/patches-statamic-cms/issues/78)).

## Profiling a request

SPX and Excimer, the usual sampling profilers for PHP, do not run on Windows: SPX ships Linux and macOS builds only, and Excimer has no Windows build files. On Windows, use the Xdebug build that Herd ships. Load it for one command only, so nothing is installed and `php.ini` is not changed:

```bash
php -d zend_extension="$HOME/.config/herd/bin/xdebug/xdebug-8.4.dll" \
    -d xdebug.mode=profile -d xdebug.start_with_request=yes \
    -d xdebug.output_dir=<scratch directory> \
    <script that boots the app and handles one request>
```

That writes one cachegrind file per process (about 660 MB for the homepage), readable with QCacheGrind or KCachegrind. To look at one region only, use `-d xdebug.mode=trace -d xdebug.trace_format=1` and call `xdebug_start_trace()` and `xdebug_stop_trace()` around it. There is nothing to remove afterwards except the output files.

**Xdebug records every call rather than sampling, and it changes the numbers.** The homepage took 25 to 31 s under it against about 4.1 s without it, and code made of many small calls looks far more expensive than it is: the referenced-field lookups were about 16% of the request under Xdebug and about 3% when timed without it. Use Xdebug to find which functions fill a region, and take every time from a run without it.

## Measuring the test server

The [Lighthouse on the test server](https://github.com/UAMS-Web/uams-statamic/actions/workflows/lighthouse-test-server.yml) workflow loads the test server's homepage five times on a mobile Slow 4G profile, each time at an address the page cache has not seen, so the application answers every run ([#2141](https://github.com/UAMS-Web/uams-statamic/issues/2141)).

1. Open the workflow, choose **Run workflow** on `main`. It needs no approval.
2. Read the result on the run's summary page: the score, first response time and LCP (the time until the largest element shows) of each run, then the median of each.

Compare a run with earlier runs of the same workflow, not with figures measured on another machine. Do not start one while a deploy is running. The run fails, and says why, when GitHub's machine cannot load the homepage. The address comes from the repository secret `TEST_SERVER_URL`.

## Related

- [Deploying](Deploying.md): the deploy scripts, including the step that rebuilds the JSON-LD copies.
- [Web server configuration](Web-server-configuration.md): browser caching for static files.
- `scripts/lighthouse-homepage.mjs`: the script that workflow runs, which can also be run by hand against a deployed site ([#2127](https://github.com/UAMS-Web/uams-statamic/issues/2127)).
