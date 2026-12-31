Most of the site's design records live in the repository, beside the code they describe, rather than in this wiki. This page says where.

| Where | What it holds |
| --- | --- |
| [`docs/DECISIONS.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/DECISIONS.md) | The decision log: every closed design decision, oldest first, with its reasons and the alternatives it rejected. Read it before reopening a question. |
| [`docs/runbooks/`](https://github.com/UAMS-Web/uams-statamic/tree/main/docs/runbooks) | Step-by-step procedures, among them the branch protection on `main`, the production queue, and the stale Vite cache fix. |
| [`docs/specs/`](https://github.com/UAMS-Web/uams-statamic/tree/main/docs/specs) | Specifications for individual features, such as the syndication feed output and the Health Talk podcast. |
| [`docs/schema/`](https://github.com/UAMS-Web/uams-statamic/tree/main/docs/schema) | How the site emits schema.org structured data. |
| `docs/input_*.md` | The migration specifications for content coming from the WordPress site, one file per area (people, Find a Doctor, pages and posts, redirects and others). |
| [`docs/assets-metadata.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/assets-metadata.md) | How asset metadata is stored in SQLite and mirrored to YAML, its sync commands, and deploy notes. |
| [`docs/accessibility/`](https://github.com/UAMS-Web/uams-statamic/tree/main/docs/accessibility), [`docs/editorial/`](https://github.com/UAMS-Web/uams-statamic/tree/main/docs/editorial), [`docs/forms/`](https://github.com/UAMS-Web/uams-statamic/tree/main/docs/forms) | Accessibility, editorial and form notes. |
| [`CONTRIBUTING.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/CONTRIBUTING.md) | The path from an issue to a merged pull request. |
| [`patches/README.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/patches/README.md) | The vendor patches applied through Composer. |

## Schema refresh and cache controls

Aether Schema owns the schema templates, editor screens, and cache commands. This site keeps its template entries, output settings, and cache settings. [Aether Schema host setup](https://github.com/UAMS-Web/aether-schema/wiki/Host-setup)

After a content edit, an HTTP request can serve the previous valid JSON-LD while the schema rebuilds after the response. The next request after the rebuild finishes can render and cache the updated page. The `SCHEMA_JSON_LD_REBUILD_LOCK_SECONDS` setting defaults to 300 seconds. Set it above the longest schema rebuild so concurrent requests share one rebuild.

The JSON-LD cache **Clear** action and `php artisan schema-templates:clear-json-ld-cache` discard previous payloads. The next request for each affected page must build its JSON-LD again. See the [schema configuration](https://github.com/UAMS-Web/uams-statamic/blob/main/config/schema_templates.php).

## Tagged URL lookup lists

The **List manager** role can manage entries in the Lookup Lists and Lookup Options collections and edit the Tagged URL Parameters global on the default site. The lookup data ships in the `content` submodule. See [Git submodules](Git-submodules.md) for updating a checkout and [the lookup-list setup](https://github.com/UAMS-Web/uams-statamic/pull/1919) for the role.

The fields of both collections and of the global come from the `uams-web/aether-redirects` add-on, not from this site's blueprints. A lookup list can list **Excluded values** to leave out of its source lists. The global holds the tagged URL parameters as one ordered **Parameters** list, in the order the source spreadsheet sets; campaign and organizational unit are list parameters, so a campaign choice selects the Term and Content lists. See [the exclusions](https://github.com/UAMS-Web/uams-statamic/pull/1944) and [the ordered parameters](https://github.com/UAMS-Web/uams-statamic/pull/1982).

A request for a tagged URL with no vanity URL is saved as an entry of the Tagged URL Requests collection (`tagged_url_requests`), and the Request a redirect form offers the tagged URL choice only when that collection exists. Its blueprint is this site's copy of the add-on's reference blueprint, because the add-on serves none for it, and its entries stay out of site search. See [the collection](https://github.com/UAMS-Web/uams-statamic/pull/2126).

## Search synonyms and stop words

The **Search Synonyms and Stop Words** global (`search_vocabulary`) holds two lists that the site search and its type-ahead apply to what a reader types. A change applies to the next search, with no reindex. Only super users can edit it, because no role grants it.

- **Synonym groups:** each group lists terms that mean the same. A search for one term also finds pages that use the others. A page that uses the term as typed ranks above a page that uses another term in the same place, such as the title. The search reads 10 words of a phrase, so put the most useful terms of a group first.
- **Stop words:** these words are left out of a search, unless it has no other word.

A phrase in quotation marks, or a word excluded with a leading `-`, is searched for as typed. The starting lists ship in the `content` submodule. See [the ticket](https://github.com/UAMS-Web/uams-statamic/issues/414) for where the terms came from.

## Google Business Profile listings

Once a brand is switched on, saving a published `people` or `clinical_locations` entry, or a scheduled publication of one, queues one listing sync 20 seconds later. Repeated saves share the job. The sync needs a queue connection that stores jobs for a worker: with the `sync` or `null` connection, nothing is queued and a warning is logged.

The sync runs only for a brand whose mode is `dry-run` (decide and log, write nothing) or `live`. A brand with no mode is off, and none has one by default. With every brand off, a save queues nothing. A `live` mode writes to Google only from the host named by `BUSINESS_PROFILE_PRODUCTION_HOST` where the marker file named by `BUSINESS_PROFILE_PRODUCTION_MARKER` is in place, and runs as a dry run anywhere else. The marker is a file outside the site's folder whose first line is the absolute path of the folder the site is in, or of a folder above it. Every server that runs the site, its queue worker or its scheduler needs one, and the Listings Sync page shows the line to write. The sign-in comes from `GOOGLE_BUSINESS_PROFILE_CLIENT_ID`, `GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET` and `GOOGLE_BUSINESS_PROFILE_REFRESH_TOKEN`; with any one missing, nothing is synced. See the [Listings Management configuration](https://github.com/UAMS-Web/aether-listings-management/blob/v0.20.0/config/aether-listings-management.php) and [the sync change](https://github.com/UAMS-Web/uams-statamic/pull/1954).

Reviews stay off until `BUSINESS_PROFILE_REVIEWS_ENABLED` is set. A user with the `view reviews` permission then sees the reviews of listings in the organizations of their user groups, under the rules that already limit which `people` entries they may edit. A review tied only to a clinic location is not shown yet. See [the review access change](https://github.com/UAMS-Web/uams-statamic/pull/1951).
