What a page request costs when the static page cache does not answer it, where that time goes, and what was checked and ruled out. Every figure here was measured; the conditions follow each one, because the numbers change with the machine and the content.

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

## The Antlers tracer cannot attribute render time

Statamic's Antlers tracer (`RuntimeTracerContract`, registered through `statamic.antlers.tracers`) does not send an exit for every enter. On one homepage request with `statamic/cms` v6.43.2:

| Node class | Enters | Exits |
| --- | ---: | ---: |
| `AntlersNode` | 2,046 | 1,594 |
| `ConditionNode` | 259 | 91 |
| `RecursiveNode` | 10 | 68 |

Summing self time on exit therefore drops time, and pairing enters with exits by node instead counts some time twice (4,450 ms of a 1,991 ms render). Per-template and per-tag figures from the tracer are not reliable; measure by removing parts of the templates, or with a sampling profiler ([#2150](https://github.com/UAMS-Web/uams-statamic/issues/2150)).

## Related

- [Deploying](Deploying.md): the deploy scripts, including the step that rebuilds the JSON-LD copies.
- [Web server configuration](Web-server-configuration.md): browser caching for static files.
- `scripts/lighthouse-homepage.mjs`: a Lighthouse run against a deployed site with the page cache bypassed ([#2127](https://github.com/UAMS-Web/uams-statamic/issues/2127)).
