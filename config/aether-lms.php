<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Aether LMS settings
|--------------------------------------------------------------------------
|
| What this application changes from the `uams-web/aether-lms` add-on's
| defaults. Laravel merges this file over the add-on's at the top level only,
| so `features` here replaces the add-on's default whole, and each of its
| switches is restated.
|
| `blocks` is off until the LMS collections exist in this site's content
| (`php artisan aether-lms:install-collections`, #2331). The Course Progress
| block's fieldset names the `lms_courses` collection, and while that
| collection is missing, opening a new entry with a page builder field in the
| Control Panel throws `CollectionNotFoundException`. Set `AETHER_LMS_BLOCKS`
| to true once the collections are installed.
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
];
