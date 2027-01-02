<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Sitemapamic: the settings this site sets itself
|--------------------------------------------------------------------------
|
| `uams-web/aether-seo` fills every Sitemapamic key this file leaves out (UAMS-Web/uams-statamic#2324):
| no taxonomy archives, no `changefreq` or `priority`, and the `include` mapping to the
| `meta_include_in_xml_sitemap` computed, which keeps non-public, non-routable and orphaned
| entries out. The cache and the other mappings keep Sitemapamic's own defaults.
|
| Each collection's inclusion gate is the add-on's `aether-seo.sitemap.inclusion` setting, and
| the `people` and `knowledge_bases` rules are registered by their providers on the add-on's
| `SitemapInclusionRules`.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Collections
    |--------------------------------------------------------------------------
    |
    | Only the collections listed here are emitted. The list has no '*', so
    | Sitemapamic does not auto-discover collections, and a plain handle selects
    | that collection's entries only, never the terms of a taxonomy attached to
    | it (that would duplicate a term archive, UAMS-Web/uams-statamic-archive#1346).
    | The front-end-facing collections are listed: `pages`, `posts`,
    | `people`, `clinical_expertise` (UAMS-Web/uams-statamic-archive#1402),
    | `clinical_locations` and `clinical_resources` (#2523),
    | `knowledge_bases` (UAMS-Web/uams-statamic-archive#1403), and the
    | `post_categories` (UAMS-Web/uams-statamic-archive#1433) and `post_tags`
    | (UAMS-Web/uams-statamic-archive#2532) structured collections. Three more have
    | a route and are left out: `people_groups`, `logos_item_categories` and
    | `classifieds`. `clinical_conditions` and `clinical_services` are listed whether
    | or not they have a route: without one, no entry has an address to emit (#2996).
    |
    */

    'collections' => [
        'pages',
        'posts',
        'people',
        'clinical_expertise',
        'clinical_locations',
        'clinical_resources',
        'clinical_conditions',
        'clinical_services',
        'knowledge_bases',
        'post_categories',
        'post_tags',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mode
    |--------------------------------------------------------------------------
    |
    | 'single' emits one <urlset> per site at {site}/sitemap.xml, and the
    | add-on's cross-site index at /sitemaps.xml links every site's sitemap. A
    | site over 50,000 URLs or 50 MB is split into numbered files under an
    | index at the same path.
    |
    */

    'mode' => 'single',

];
