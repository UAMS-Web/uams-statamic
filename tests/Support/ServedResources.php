<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\View;
use Illuminate\View\FileViewFinder;
use RuntimeException;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Fieldset as StatamicFieldset;

/**
 * The blueprint, fieldset and view directories the site serves, from the site and from its add-ons.
 *
 * Each `uams-web/aether-*` add-on registers its own directories when it boots: blueprint
 * namespaces with `Blueprint::addNamespace()`, fieldset namespaces with
 * `Fieldset::addNamespace()`, and view locations and hints with Laravel's view finder. The lists
 * here are read from those registrations after the application boots, so a guard that scans them
 * reads every file the site can serve, and an add-on added later is scanned with no edit to any
 * test (UAMS-Web/uams-statamic#1810). Third-party packages (Statamic itself, Peak tools,
 * Sitemapamic) are left out: the guards hold this repository's files and its own add-ons to its
 * rules, not someone else's.
 *
 * Every directory is returned as an absolute path with forward slashes. Blueprint and view
 * directories are keyed by their path relative to the project root, so a source label reads the
 * same on Windows as on macOS; fieldset directories are keyed by namespace, and `label()` gives
 * their path.
 */
final class ServedResources
{
    /**
     * Where the site's own add-ons are installed, relative to the project root.
     */
    private const string ADDON_PREFIX = 'vendor/uams-web/aether-';

    /**
     * The site's blueprint directories and every blueprint namespace an add-on registers.
     *
     * The fields of the site's forms are in the private forms submodule (#2890), so their
     * directory is listed only where that submodule is checked out.
     *
     * @return array<string, string> Path relative to the project root => absolute directory.
     */
    public static function blueprintDirectories(): array
    {
        // The site's own blueprints come first
        $directories = [self::label(resource_path('blueprints')) => self::normalize(resource_path('blueprints'))];

        // Then the fields of its forms
        $formFields = resource_path('forms/blueprints');

        if (is_dir($formFields)) {
            $directories[self::label($formFields)] = self::normalize($formFields);
        }

        // Then each directory an add-on registered, in the order it registered them
        foreach (Blueprint::getAdditionalNamespaces() as $directory) {
            if (is_string($directory) && self::isAddon($directory)) {
                $directories[self::label($directory)] = self::normalize($directory);
            }
        }

        return $directories;
    }

    /**
     * The site's fieldset directory and every fieldset namespace an add-on registers.
     *
     * Keyed by namespace, the empty string being the site's own fieldsets, because a blueprint
     * names an add-on fieldset as `<namespace>::<handle>`. The directory is worked out from the
     * files of the fieldsets Statamic lists, since the repository keeps its namespace map private.
     * A namespace whose fieldsets are all overridden in the site resolves to no add-on directory
     * and is left out; the overrides are read with the site's own fieldsets.
     *
     * @return array<string, string> Namespace => absolute directory.
     */
    public static function fieldsetDirectories(): array
    {
        // The site's own fieldsets carry no namespace
        $directories = ['' => self::normalize(resource_path('fieldsets'))];

        foreach (Fieldset::all() as $fieldset) {
            // Only namespaced fieldsets come from a package
            $qualified = $fieldset instanceof StatamicFieldset ? $fieldset->handle() : null;

            if ($qualified === null || ! str_contains($qualified, '::')) {
                continue;
            }

            [$namespace, $handle] = explode('::', $qualified, 2);

            if (isset($directories[$namespace])) {
                continue;
            }

            // Strip the handle's own path off the file it was read from to reach the namespace's
            // directory. `path()` is no use here: it always answers inside the site's directory.
            $initial = $fieldset->initialPath();

            if (! is_string($initial)) {
                continue;
            }

            $path = self::normalize($initial);
            $relative = str_replace('.', '/', $handle).'.yaml';

            if (str_ends_with($path, '/'.$relative) && self::isAddon($path)) {
                $directories[$namespace] = substr($path, 0, -strlen('/'.$relative));
            }
        }

        return $directories;
    }

    /**
     * The site's view directory and every view location or hint an add-on registers.
     *
     * A directory inside another one in the list is dropped, so no file is read twice: the site's
     * `resources/views/vendor/...` overrides are already inside `resources/views`.
     *
     * @return array<string, string> Path relative to the project root => absolute directory.
     */
    public static function viewDirectories(): array
    {
        $finder = View::getFinder();

        if (! $finder instanceof FileViewFinder) {
            throw new RuntimeException('The view finder is not a FileViewFinder, so its locations cannot be listed.');
        }

        // Collect every location and every hinted path the finder searches
        $candidates = [resource_path('views')];

        foreach ([$finder->getPaths(), ...array_values($finder->getHints())] as $paths) {
            foreach ((array) $paths as $path) {
                if (is_string($path)) {
                    $candidates[] = $path;
                }
            }
        }

        // Keep the site's own views and the add-ons', each once
        $kept = [];
        $siteViews = self::normalize(resource_path('views'));

        foreach ($candidates as $candidate) {
            $directory = self::normalize($candidate);

            if (is_dir($directory) && ($directory === $siteViews || str_starts_with($directory, $siteViews.'/') || self::isAddon($directory))) {
                $kept[$directory] = true;
            }
        }

        // Drop a directory that sits inside another kept one
        $directories = [];

        foreach (array_keys($kept) as $directory) {
            foreach (array_keys($kept) as $other) {
                if ($other !== $directory && str_starts_with($directory, $other.'/')) {
                    continue 2;
                }
            }

            $directories[self::label($directory)] = $directory;
        }

        return $directories;
    }

    /**
     * Whether a directory or file belongs to one of the site's own add-ons.
     *
     * @param  string  $path  An absolute path.
     */
    public static function isAddon(string $path): bool
    {
        return str_starts_with(self::label($path), self::ADDON_PREFIX);
    }

    /**
     * A path relative to the project root, with forward slashes.
     *
     * @param  string  $path  An absolute path inside the project.
     */
    public static function label(string $path): string
    {
        $root = self::normalize(base_path()).'/';
        $path = self::normalize($path);

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    /**
     * An absolute path with `..` resolved and forward slashes.
     *
     * @param  string  $path  A path that may carry `..` segments or backslashes.
     */
    private static function normalize(string $path): string
    {
        $real = realpath($path);

        return rtrim(str_replace('\\', '/', $real === false ? $path : $real), '/');
    }
}
