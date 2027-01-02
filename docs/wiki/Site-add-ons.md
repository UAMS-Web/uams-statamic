Use this guide to find the settings and code behind a site feature. The [site's dependency list](https://github.com/UAMS-Web/uams-statamic/blob/main/composer.json) names the packages, and [the lock file](https://github.com/UAMS-Web/uams-statamic/blob/main/composer.lock) records the versions installed together.

## Before updating a site

- **Points of interest.** The collection and its [search index](https://github.com/UAMS-Web/uams-statamic/blob/main/config/statamic/search.php) changed from `facilities` to `points_of_interest`. Update custom queries and collection references that still use the old name. Keep the [content submodule](Git-submodules.md) at the revision the site records so the collection and its pickers agree.
- **Courses.** The [course settings](https://github.com/UAMS-Web/uams-statamic/blob/main/config/aether-lms.php) keep `AETHER_LMS_BLOCKS` off by default. Leave it off until the course collections exist. The Course Progress block looks up `lms_courses` when an editor opens a page builder. The database migrations alone do not create the content collections. The add-on provides `php artisan aether-lms:install-collections` for that separate step.

## Before sending a campaign

**Warning. Anyone with the link can read an archived campaign without signing in.** The site blocks new campaign sends by default. That block leaves existing public pages accessible.

The [sending policy](https://github.com/UAMS-Web/uams-statamic/blob/main/config/campaign-email-policy.php) must allow the campaign's purpose and the source of the addresses. The default list of allowed combinations is empty. This also applies to one-time sends to pasted addresses.

The [public archive](https://github.com/UAMS-Web/uams-statamic/blob/main/config/aether-email-builder.php) leaves out the recipient list. The subject becomes the page title. The preview text can appear when someone shares the link. Names and addresses typed into the message remain visible. **If the subject, preview text or message contains private information, do not send the campaign.**

The sending site shows the latest sent copy at `/email-archive/{campaign}`. Editing the campaign afterward does not change that public copy.

## Accounts and editing

Visitors have no accounts on a site unless [the account settings](https://github.com/UAMS-Web/uams-statamic/blob/main/config/front_end_accounts.php) name that site, and none is named yet. Anywhere else the header has no "Log in" link, and the account pages and the classifieds posting pages answer "not found". Signing in to the Control Panel is separate and always available. Where accounts are on, the account menu and password reset form come from `aether-frontend-users`. Single sign-on is separate. The `aether-sso` add-on leaves it off by default. When enabled, sign-in starts at `/sso/login`. See [the example settings](https://github.com/UAMS-Web/uams-statamic/blob/main/.env.example) for `AETHER_SSO_ENABLED` and the other settings. Leave unused settings commented out so they keep their defaults.

The [admin bar](https://github.com/UAMS-Web/uams-statamic/blob/main/config/statamic/admin-bar.php) defaults to the full menu. The layout places it with `{{ admin_bar }}`, so automatic placement is off. See [Roles](Roles.md) for the permissions behind the menus.

## Where to make a change

| Feature | Where to look |
| --- | --- |
| Search engines | `aether-seo` supplies the page metadata, `/robots.txt` and the index at `/sitemaps.xml`. Sitemapamic serves each site's `/sitemap.xml`. |
| Site identity | `aether-multisite-identities` supplies `get_global`, `global_origin`, the footer logo and the child sites field. It also supplies `php artisan multisite:audit-department-hubs`. |
| Media and maps | `aether-media-embeds` supplies video, audio, `rss_feed` and the `box_mime` modifier. `aether-map-embeds` supplies the public map viewer and `static_map_url`. |
| UAMS Health Talk | `aether-media-embeds` owns the dashboard widget, daily sync and `php artisan podcasts:sync-health-talk`. The widget requires the `run uams health talk sync` permission. The site includes a podcast's host and guest credits from `podcast_credits` in each person's credited content. The site keeps [the feed settings](https://github.com/UAMS-Web/uams-statamic/blob/main/config/uams_health_talk.php). |
| Clinical data | `php artisan clinical-apis:list` lists the endpoints registered with `aether-clinical-apis`. See [Clinical location editor](Roles.md#clinical-location-editor) for the group settings that limit edits to a clinic. |

## Clinical lists

The health site has four lists. Three of them moved to the addresses they have on `uamshealth.com` ([#2768](https://github.com/UAMS-Web/uams-statamic/issues/2768)).

| List | Address |
| --- | --- |
| Providers | `/health/provider` |
| Locations | `/health/location` |
| Clinical resources | `/health/clinical-resource` |
| Areas of expertise | `/health/expertise` |

`aether-clinical` supplies the templates. The server does the searching, filtering and paging, so a list works without JavaScript. What a visitor chose is in the address, such as `?q=` for a search, so a filtered list can be linked to.

An area of expertise is one page, without a menu, a header name or section pages of its own. `AOE_SECTION_MENU` in [the example settings](https://github.com/UAMS-Web/uams-statamic/blob/main/.env.example) switches those on together. It stays off until after launch.

An import does not redirect the old addresses by itself. Run the redirect commands afterward, in the order given in [`docs/input_redirects.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/input_redirects.md).

### Turn the condition and treatment pages on or off

Conditions and treatments keep their public pages until after launch ([#2995](https://github.com/UAMS-Web/uams-statamic/issues/2995)). The only switch is the `route` line of each collection in the `content` submodule. No code changes.

| File in `content` | Route while the pages are on |
| --- | --- |
| `collections/clinical_conditions.yaml` | `route: '/condition/{slug}'` |
| `collections/clinical_services.yaml` | `route: '/treatment/{slug}'` |

With the line, an entry has a page, names on other pages link to it, and it is in site search and the sitemap. Without the line, the names print as plain text, and an old address goes to the entry's area of expertise.

After the change is on the server, run these in order:

1. `php artisan statamic:stache:refresh`
2. `php artisan schema-templates:clear-json-ld-cache`
3. `php artisan statamic:search:update --all`
4. `php artisan statamic:static:clear`

**Before turning the pages off**, make sure the redirect commands ran in the order given in [`docs/input_redirects.md`](https://github.com/UAMS-Web/uams-statamic/blob/main/docs/input_redirects.md). In another order, an old address can redirect to itself.

## Link checks

**Tools, Utilities, Link Health** lists what the last full scan found on every site the user may open. A dashboard widget counts the broken links of the current site. The report is empty until a full scan has finished on this release.

Two permissions control it, and no [role](Roles.md) holds either one. Until a role does, only super users see the report.

| Permission | What it allows |
| --- | --- |
| `access link_health utility` | Open the report and see the widget |
| `dismiss link health findings` | Accept a finding, so it leaves the list after the next scan |

A dismissed finding comes back when its state changes or when the dismissal is withdrawn. The record keeps who accepted it, and why.

A link that works only through a redirect is listed with the address to use instead. A link to a section that the page does not have is found by a separate weekly scan, `php artisan link-health:scan --anchors`. See [Scheduled tasks](Scheduled-tasks.md#the-link-scans-need-a-longer-limit) for what the full scans need from the queue.

The site keeps [link scan history](https://github.com/UAMS-Web/uams-statamic/blob/main/app/Services/LinkHealth/RunStore.php) separately for each site, collection and entry selection. Pass an entry ID with the `--entry` option of `php artisan link-health:scan` to compare one entry with its previous scan under the same filters. Saving entries no longer pushes the latest full scan out of the history.
