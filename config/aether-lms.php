<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Aether LMS settings
|--------------------------------------------------------------------------
|
| What this application changes from the `uams-web/aether-lms` add-on's
| defaults. Laravel merges this file over the add-on's at the top level only,
| so each group here replaces the add-on's default whole, and each of its
| settings is restated.
|
| `blocks` is off until the LMS collections exist in this site's content
| (`php artisan aether-lms:install-collections`, #2331). The Course Progress
| block's fieldset names the `lms_courses` collection, and while that
| collection is missing, opening a new entry with a page builder field in the
| Control Panel throws `CollectionNotFoundException`. Set `AETHER_LMS_BLOCKS`
| to true once the collections are installed.
|
| `certificates.timezone` is the site's display time zone. Left empty, a
| certificate would print the completion date in the application's zone, UTC,
| so a course completed at 7:00 PM Central would be dated the next day.
|
*/

return [
    'features' => [
        'structure' => (bool) env('AETHER_LMS_STRUCTURE', true),
        'quizzes' => (bool) env('AETHER_LMS_QUIZZES', true),
        'enrollment' => (bool) env('AETHER_LMS_ENROLLMENT', true),
        'progress' => (bool) env('AETHER_LMS_PROGRESS', true),
        'certificates' => (bool) env('AETHER_LMS_CERTIFICATES', true),
        'dashboard' => (bool) env('AETHER_LMS_DASHBOARD', true),
        'groups' => (bool) env('AETHER_LMS_GROUPS', true),
        'reporting' => (bool) env('AETHER_LMS_REPORTING', true),
        'blocks' => (bool) env('AETHER_LMS_BLOCKS', false),
    ],

    'certificates' => [
        'disk' => env('AETHER_LMS_CERTIFICATE_DISK', 'local'),
        'date_format' => env('AETHER_LMS_CERTIFICATE_DATE_FORMAT', 'F j, Y'),
        'timezone' => env('AETHER_LMS_CERTIFICATE_TIMEZONE', env('STATAMIC_DISPLAY_TIMEZONE', 'America/Chicago')),
        'logo_container' => env('AETHER_LMS_CERTIFICATE_LOGO_CONTAINER'),
        'requests_per_minute' => (int) env('AETHER_LMS_CERTIFICATE_REQUESTS', 30),
        'browsershot' => [
            'node_binary' => env('AETHER_LMS_NODE_BINARY'),
            'npm_binary' => env('AETHER_LMS_NPM_BINARY'),
            'node_modules_path' => env('AETHER_LMS_NODE_MODULES_PATH'),
            'chrome_path' => env('AETHER_LMS_CHROME_PATH'),
            'timeout' => (int) env('AETHER_LMS_CERTIFICATE_TIMEOUT', 60),
            'no_sandbox' => (bool) env('AETHER_LMS_CHROME_NO_SANDBOX', false),
        ],
    ],
];
