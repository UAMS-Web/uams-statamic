<?php

declare(strict_types=1);

use Scripts\SearchUpdateProxy\ContentDirectory;

/**
 * How the search update measurement recognizes a store on the application's own content (#2609).
 *
 * @command  php artisan test --compact tests/Unit/Scripts/SearchUpdateProxyContentDirectoryTest.php
 */
beforeEach(function () {
    // Loaded here, not at the top, and with include, so a missing file fails the tests by name
    include_once dirname(__DIR__, 3).'/scripts/search-update-proxy/ContentDirectory.php';
});

it('finds a directory under the content root with either separator', function (string $directory) {
    expect(ContentDirectory::below($directory, 'C:\\app/content'))->toBe('/collections');
})->with([
    'backslashes' => ['C:\\app\\content\\collections'],
    'forward slashes' => ['C:/app/content/collections'],
])->coversNothing();

it('leaves a directory elsewhere alone', function () {
    expect(ContentDirectory::below('C:\\app\\resources', 'C:\\app/content'))->toBeNull();
})->coversNothing();
