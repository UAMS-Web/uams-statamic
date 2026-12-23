<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Enable Admin Bar
    |--------------------------------------------------------------------------
    |
    | Master switch for the frontend admin bar. When false, nothing is injected
    | or rendered for any user.
    |
    */
    'enabled' => env('STATAMIC_ADMIN_BAR_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Display Mode
    |--------------------------------------------------------------------------
    |
    | Choose which built-in items are shown by default:
    | - 'minimal': CP home, edit current page, publish toggle, multi-site
    |              switcher, cache menu (with per-route clear), environment,
    |              and user menu.
    | - 'full':    Everything in minimal plus Collections, Taxonomies, Globals,
    |              and Assets dropdowns.
    |
    | This application uses 'full', so editors keep the content menus they had
    | before 1.0.0 (UAMS-Web/uams-statamic#2286).
    |
    */
    'mode' => env('STATAMIC_ADMIN_BAR_MODE', 'full'),

    /*
    |--------------------------------------------------------------------------
    | Module Overrides
    |--------------------------------------------------------------------------
    |
    | Enable or disable individual built-in modules regardless of mode.
    | Supported keys: home, navigation, edit, publish_toggle, site_switcher,
    | cache, environment, user.
    |
    */
    'modules' => [],

    /*
    |--------------------------------------------------------------------------
    | Auto-Inject
    |--------------------------------------------------------------------------
    |
    | Automatically inject the admin bar into frontend HTML responses right
    | after the opening <body> tag. Disable this if you prefer placing the
    | {{ admin_bar }} tag or @adminBar Blade directive manually.
    |
    | This application places the bar by hand, with the {{ admin_bar }} tag in
    | resources/views/layout.antlers.html, so auto-injection stays off: the bar
    | appears only where a template places it. The package already skips
    | injection on a page where the tag has rendered, so the setting matters for
    | templates without the tag (UAMS-Web/uams-statamic#2286).
    |
    */
    'auto_inject' => false,

    /*
    |--------------------------------------------------------------------------
    | Boot Script Delivery
    |--------------------------------------------------------------------------
    |
    | How the tiny cookie-check boot script is delivered on frontend pages:
    | - 'inline':   Zero extra HTTP requests; auto-attaches Vite::cspNonce()
    |               on uncached pages.
    | - 'external': Loads a small self-hosted script tag with zero inline JS,
    |               for strict CSP setups that disallow inline scripts on
    |               statically cached pages.
    |
    */
    'boot_script' => 'inline',

    /*
    |--------------------------------------------------------------------------
    | Open Links in New Tab
    |--------------------------------------------------------------------------
    |
    | Whether Control Panel links in the admin bar open in a new browser tab.
    |
    */
    'new_tab' => true,

    /*
    |--------------------------------------------------------------------------
    | Hint Cookie Name
    |--------------------------------------------------------------------------
    |
    | Non-HttpOnly cookie set when an authorized editor logs in so statically
    | cached pages only boot the admin bar for editors and stay zero-overhead
    | for regular visitors.
    |
    */
    'cookie' => 'statamic_admin_bar',

    /*
    |--------------------------------------------------------------------------
    | Glide Image Cache Stats
    |--------------------------------------------------------------------------
    |
    | Count cached Glide image files when opening the cache menu. Disable this
    | on sites with very large or remote (S3) Glide caches.
    |
    */
    'image_cache_stats' => true,

];
