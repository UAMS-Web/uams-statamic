<?php

declare(strict_types=1);

use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\AssetContainer;

/**
 * Resolve a file that moved into `uams-web/aether-people` (#696) to the add-on's copy.
 *
 * Takes the path the file had in the site, relative to `resources/` (with or without
 * that prefix), and returns the absolute path of the installed add-on's file. Three
 * directories were renamed in the move; every other path keeps its shape.
 *
 * @param  string  $siteRelative  The file's former site path, such as
 *                                `blueprints/collections/people/person.yaml`.
 * @return string The absolute path of the add-on's copy.
 */
function aetherPeopleResourcePath(string $siteRelative): string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the three directories the add-on renamed
    $renamed = [
        'blueprints/collections/' => 'collection-blueprints/',
        'views/vendor/statamic/forms/fields/' => 'field-views/forms/fields/',
        'views/vendor/aether-search/cards/' => 'search-views/cards/',
    ];

    foreach ($renamed as $from => $to) {
        // Check whether the path sits under a renamed directory
        if (str_starts_with($relative, $from)) {
            $relative = $to.substr($relative, strlen($from));

            break;
        }
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-people/resources/'.$relative);

    // Fail loudly rather than let a caller read a missing file as empty
    if (! is_file($path)) {
        throw new RuntimeException(sprintf('No aether-people file at %s (from %s).', $path, $siteRelative));
    }

    return $path;
}

/**
 * Resolve a resource the site serves, whether it lives in the site or in an add-on.
 *
 * A host copy shadows the add-on's, as Statamic resolves views and blueprints, so the
 * site's file wins when it exists and the add-on's is read otherwise: a form-field partial
 * from `uams-web/aether-fieldtypes` (#996 to #999), anything else from
 * `uams-web/aether-people`. Used by tests whose datasets mix files that stayed in the site
 * with files that moved (#696).
 *
 * @param  string  $siteRelative  The path relative to `resources/` (with or without that
 *                                prefix), as it was in the site.
 * @return string The absolute path of the file the site serves.
 */
function servedResourcePath(string $siteRelative): string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Prefer the site's own copy, which shadows the add-on's
    $sitePath = resource_path($relative);

    if (is_file($sitePath)) {
        return $sitePath;
    }

    // A form-field partial that moved into the fieldtype add-on
    $fieldsPrefix = 'views/vendor/statamic/forms/fields/';

    if (str_starts_with($relative, $fieldsPrefix)) {
        $fieldtypesPath = base_path('vendor/uams-web/aether-fieldtypes/resources/views/forms/fields/'.substr($relative, strlen($fieldsPrefix)));

        if (is_file($fieldtypesPath)) {
            return $fieldtypesPath;
        }
    }

    // A page-builder file that moved into the page-builder add-on (#1615)
    $pageBuilderPath = aetherPageBuilderResourcePathOrNull($relative);

    if ($pageBuilderPath !== null) {
        return $pageBuilderPath;
    }

    // A media view that moved from the page-builder add-on into the media embeds add-on (#2402)
    $mediaEmbedsPath = base_path('vendor/uams-web/aether-media-embeds/resources/'.$relative);

    if (is_file($mediaEmbedsPath)) {
        return $mediaEmbedsPath;
    }

    // A posts file that moved into the posts add-on (#1617)
    $postsPath = aetherPostsResourcePathOrNull($relative);

    if ($postsPath !== null) {
        return $postsPath;
    }

    // A classifieds file that moved into the classifieds add-on (#1618)
    $classifiedsPath = aetherClassifiedsResourcePathOrNull($relative);

    if ($classifiedsPath !== null) {
        return $classifiedsPath;
    }

    // A knowledge base file that moved into the knowledge base add-on (#1619)
    $knowledgeBasePath = aetherKnowledgeBaseResourcePathOrNull($relative);

    if ($knowledgeBasePath !== null) {
        return $knowledgeBasePath;
    }

    // A logo list file that moved into the logo list add-on (#1620)
    $logoListPath = aetherLogoListResourcePathOrNull($relative);

    if ($logoListPath !== null) {
        return $logoListPath;
    }

    // A clinical file that moved into the clinical add-on (#1612)
    $clinicalPath = aetherClinicalResourcePathOrNull($relative);

    if ($clinicalPath !== null) {
        return $clinicalPath;
    }

    // A pages file that moved into the pages add-on (#1623)
    $pagesPath = aetherPagesResourcePathOrNull($relative);

    if ($pagesPath !== null) {
        return $pagesPath;
    }

    // An account page that moved from the pages add-on into the front-end users add-on
    $frontendUsersPath = aetherFrontendUsersResourcePathOrNull($relative);

    if ($frontendUsersPath !== null) {
        return $frontendUsersPath;
    }

    // Fall back to aether-people, which throws when it has no such file either
    return aetherPeopleResourcePath($relative);
}

/**
 * Return the `uams-web/aether-page-builder` copy of a former site resource, or null.
 *
 * The add-on serves its files at the same path relative to `resources/` the site used,
 * so no directory is renamed (#1615).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherPageBuilderResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-page-builder/resources/'.$relative);

    return is_file($path) ? $path : null;
}

/**
 * Resolve a file that moved into `uams-web/aether-page-builder` (#1615) to the add-on's copy.
 *
 * @param  string  $siteRelative  The file's former site path, such as
 *                                `fieldsets/uamsweb_set_video_box.yaml`.
 * @return string The absolute path of the add-on's copy.
 */
function aetherPageBuilderResourcePath(string $siteRelative): string
{
    // Fail loudly rather than let a caller read a missing file as empty
    $path = aetherPageBuilderResourcePathOrNull($siteRelative);

    if ($path === null) {
        throw new RuntimeException(sprintf('No aether-page-builder file for %s.', $siteRelative));
    }

    return $path;
}

/**
 * Return the `uams-web/aether-posts` copy of a former site resource, or null.
 *
 * The add-on keeps every path relative to `resources/` except collection blueprints, which
 * it serves from `collection-blueprints/` (#1617).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherPostsResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the one directory the add-on renamed
    if (str_starts_with($relative, 'blueprints/collections/')) {
        $relative = 'collection-blueprints/'.substr($relative, strlen('blueprints/collections/'));
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-posts/resources/'.$relative);

    return is_file($path) ? $path : null;
}

/**
 * Return the `uams-web/aether-classifieds` copy of a former site resource, or null.
 *
 * The add-on keeps every path relative to `resources/` except collection blueprints, which
 * it serves from `collection-blueprints/` (#1618).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherClassifiedsResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the one directory the add-on renamed
    if (str_starts_with($relative, 'blueprints/collections/')) {
        $relative = 'collection-blueprints/'.substr($relative, strlen('blueprints/collections/'));
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-classifieds/resources/'.$relative);

    return is_file($path) ? $path : null;
}

/**
 * Return the `uams-web/aether-knowledge-base` copy of a former site resource, or null.
 *
 * The add-on keeps every path relative to `resources/` except collection blueprints, which
 * it serves from `collection-blueprints/` (#1619).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherKnowledgeBaseResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the one directory the add-on renamed
    if (str_starts_with($relative, 'blueprints/collections/')) {
        $relative = 'collection-blueprints/'.substr($relative, strlen('blueprints/collections/'));
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-knowledge-base/resources/'.$relative);

    return is_file($path) || is_dir($path) ? $path : null;
}

/**
 * Return the `uams-web/aether-logo-list` copy of a former site resource, or null.
 *
 * The add-on keeps every path relative to `resources/` except collection blueprints, which
 * it serves from `collection-blueprints/` (#1620).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherLogoListResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the one directory the add-on renamed
    if (str_starts_with($relative, 'blueprints/collections/')) {
        $relative = 'collection-blueprints/'.substr($relative, strlen('blueprints/collections/'));
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-logo-list/resources/'.$relative);

    return is_file($path) ? $path : null;
}

/**
 * Return the `uams-web/aether-clinical` copy of a former site resource, or null.
 *
 * The add-on keeps every path relative to `resources/` except two renamed directories (#1612).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherClinicalResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the two directories the add-on renamed
    $renamed = [
        'blueprints/collections/' => 'collection-blueprints/',
        'views/vendor/aether-search/cards/' => 'search-views/cards/',
    ];

    foreach ($renamed as $from => $to) {
        // Check whether the path sits under a renamed directory
        if (str_starts_with($relative, $from)) {
            $relative = $to.substr($relative, strlen($from));

            break;
        }
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-clinical/resources/'.$relative);

    return is_file($path) ? $path : null;
}

/**
 * Return the `uams-web/aether-pages` copy of a former site resource, or null.
 *
 * The add-on keeps every path relative to `resources/` except collection blueprints, which
 * it serves from `collection-blueprints/` (#1623).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherPagesResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the one directory the add-on renamed
    if (str_starts_with($relative, 'blueprints/collections/')) {
        $relative = 'collection-blueprints/'.substr($relative, strlen('blueprints/collections/'));
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-pages/resources/'.$relative);

    return is_file($path) ? $path : null;
}

/**
 * Return the `uams-web/aether-frontend-users` copy of a former site page view, or null.
 *
 * The add-on serves its account pages from `templates/pages/`, which the site kept in
 * `views/pages/`. `aether-pages` carried them until its 0.4.0 (#2793).
 *
 * @param  string  $siteRelative  The file's former site path, relative to `resources/`
 *                                (with or without that prefix).
 * @return string|null The absolute path of the add-on's copy, or null when it ships none.
 */
function aetherFrontendUsersResourcePathOrNull(string $siteRelative): ?string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Map the one directory the add-on renamed
    if (str_starts_with($relative, 'views/pages/')) {
        $relative = 'templates/pages/'.substr($relative, strlen('views/pages/'));
    }

    // Build the path inside the installed add-on
    $path = base_path('vendor/uams-web/aether-frontend-users/resources/'.$relative);

    return is_file($path) ? $path : null;
}

/**
 * Resolve a resource the site serves from the site, the page-builder add-on, the posts add-on,
 * the classifieds add-on, the knowledge base add-on, the logo list add-on, the pages add-on or
 * the clinical add-on.
 *
 * The site's copy shadows the add-ons', and the call throws when none has the file.
 *
 * @param  string  $siteRelative  The path relative to `resources/` (with or without that prefix).
 * @return string The absolute path of the file the site serves.
 */
function siteOrPageBuilderResourcePath(string $siteRelative): string
{
    // Drop the leading `resources/` a caller may have kept
    $relative = preg_replace('#^resources/#', '', $siteRelative) ?? $siteRelative;

    // Prefer the site's own copy, which shadows the add-on's
    $sitePath = resource_path($relative);

    if (is_file($sitePath)) {
        return $sitePath;
    }

    // A posts file that moved into the posts add-on (#1617)
    $postsPath = aetherPostsResourcePathOrNull($relative);

    if ($postsPath !== null) {
        return $postsPath;
    }

    // A classifieds file that moved into the classifieds add-on (#1618)
    $classifiedsPath = aetherClassifiedsResourcePathOrNull($relative);

    if ($classifiedsPath !== null) {
        return $classifiedsPath;
    }

    // A knowledge base file that moved into the knowledge base add-on (#1619)
    $knowledgeBasePath = aetherKnowledgeBaseResourcePathOrNull($relative);

    if ($knowledgeBasePath !== null) {
        return $knowledgeBasePath;
    }

    // A logo list file that moved into the logo list add-on (#1620)
    $logoListPath = aetherLogoListResourcePathOrNull($relative);

    if ($logoListPath !== null) {
        return $logoListPath;
    }

    // A clinical file that moved into the clinical add-on (#1612)
    $clinicalPath = aetherClinicalResourcePathOrNull($relative);

    if ($clinicalPath !== null) {
        return $clinicalPath;
    }

    // A pages file that moved into the pages add-on (#1623)
    $pagesPath = aetherPagesResourcePathOrNull($relative);

    if ($pagesPath !== null) {
        return $pagesPath;
    }

    // Otherwise the page builder's copy, which throws when it is missing too
    return aetherPageBuilderResourcePath($relative);
}

/**
 * Create the asset containers the add-on's person blueprint names, in an isolated Stache.
 *
 * The person blueprint ships in `uams-web/aether-people` as a namespaced blueprint, which
 * an isolated test still resolves after it re-roots the blueprint directory (#696). Its
 * `portraits` and `portraits_wide` assets fields then need their containers to augment,
 * and the site's content holds both, but an isolated Stache starts empty. A test that
 * renders a `people` entry calls this in its setup.
 */
function makePersonPortraitContainers(): void
{
    // Save each container the person blueprint's portrait fields name, on its own disk
    foreach (['portraits' => 'Portraits', 'portraits_wide' => 'Wide Portraits'] as $handle => $title) {
        $container = mustBe(StatamicAssetContainer::class, AssetContainer::make($handle), "the {$handle} container");
        $container->title($title);
        $container->disk($handle);
        $container->save();
    }
}
