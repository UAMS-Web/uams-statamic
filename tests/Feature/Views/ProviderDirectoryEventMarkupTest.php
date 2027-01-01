<?php

declare(strict_types=1);

/**
 * The provider list's markup is the `aether-clinical` add-on's, while the script that reports
 * searches, filters and selected results is the site's (`resources/js/fad-directory-events.js`,
 * #2788). A renamed class or field in the add-on would stop the events without an error, so each
 * part the script reads is checked in the installed add-on's views.
 *
 * @command  php artisan test --compact tests/Feature/Views/ProviderDirectoryEventMarkupTest.php
 */
it('keeps the markup the directory events read', function (string $view, string $markup): void {
    $source = file_get_contents(dirname(__DIR__, 3)."/vendor/uams-web/aether-clinical/resources/views/people/provider/{$view}.antlers.html");

    expect($source)->toBeString()->toContain($markup);
})->with([
    'the filter form' => ['_directory_filters', 'id="providers-filter" role="search" class="providers-filter"'],
    'the name search' => ['_directory_filters', '<input type="search" id="provider_directory_search" name="q"'],
    'the letter filter' => ['_directory_filters', 'name="alpha"'],
    'the list' => ['_listing', 'list_class="person-list"'],
    'the result count' => ['_listing', 'providers-result-count">{{ if paginate:total_items > paginate:items_per_page'],
    'the order of the list' => ['_listing', 'name="sort" form="providers-filter"'],
    'the chosen filters' => ['_listing', 'providers-selections'],
    'a provider' => ['_row', 'class="col-12 item-container'],
    "the provider's locations" => ['_row', 'col-12 secondary'],
])->coversNothing();
