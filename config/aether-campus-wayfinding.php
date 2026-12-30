<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Aether Campus Wayfinding settings
|--------------------------------------------------------------------------
|
| What this application changes from the `uams-web/aether-campus-wayfinding`
| add-on's defaults. The site serves the add-on's endpoints to the UAMS
| wayfinding app (#2441) and, of its pages, only the ones a posted QR code
| opens (#2467). Laravel merges this file over
| the add-on's at the top level only, so each group here replaces the add-on's
| whole and restates every key of it.
|
*/

return [

    // The Campus Map block stays out of the page builder until a page is to show it
    'map' => [
        'block' => (bool) env('AETHER_CAMPUS_WAYFINDING_MAP_BLOCK', false),
        'style_url' => env('AETHER_CAMPUS_WAYFINDING_MAP_STYLE_URL'),
    ],

    // The campus walkways, in the content submodule. Until that file is there, a route request
    // between two places with coordinates answers that routes are unavailable and logs an error.
    'routing' => [
        'paths' => env('AETHER_CAMPUS_WAYFINDING_ROUTING_PATHS', 'content/wayfinding/walkways.geojson'),
        'snap_distance' => (float) env('AETHER_CAMPUS_WAYFINDING_ROUTING_SNAP_DISTANCE', 75),
        'walking_speed' => (float) env('AETHER_CAMPUS_WAYFINDING_ROUTING_WALKING_SPEED', 1.2),
        'rate_limit' => (int) env('AETHER_CAMPUS_WAYFINDING_ROUTING_RATE_LIMIT', 30),
        'directory_url' => env('AETHER_CAMPUS_WAYFINDING_DIRECTORY_URL'),
    ],

    // No floor plan pages. An empty container also keeps the add-on from writing one of its own
    // into the content submodule on every Composer install.
    'floor_plans' => [
        'url' => env('AETHER_CAMPUS_WAYFINDING_FLOOR_PLANS_URL', ''),
        'container' => env('AETHER_CAMPUS_WAYFINDING_FLOOR_PLANS_CONTAINER', ''),
    ],

    // No place directory pages
    'directory' => [
        'url' => env('AETHER_CAMPUS_WAYFINDING_DIRECTORY_PAGES_URL', ''),
    ],

    // The page a posted QR code opens, at `/campus/at/{code}`. The address is printed on signs, so
    // changing it breaks every posted code; it is not read from the environment for that reason.
    // The same path is kept out of the page cache in `config/statamic/static_caching.php`.
    'anchors' => [
        'url' => 'campus/at',
    ],

];
