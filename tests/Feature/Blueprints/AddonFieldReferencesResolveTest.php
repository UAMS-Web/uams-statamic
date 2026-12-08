<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/**
 * #1884: an add-on release can stop serving a field the site still names
 * through that add-on's namespace (`aether-clinical` v0.6.0 moved
 * `uamsweb_common_fad.clinical_locations`, `open`, `close` and `time_comment`
 * to `aether-shared`). Statamic then throws `Field … not found` only when a
 * blueprint holding the reference is rendered. This reads every
 * `aether-*::<fieldset>.<handle>` reference under `resources/` and requires
 * the installed add-on's fieldset to define that handle, so a dependency move
 * that drops one fails here, by name.
 *
 * @command php artisan test --compact tests/Feature/Blueprints/AddonFieldReferencesResolveTest.php
 */

/**
 * Every `field:` string reference anywhere in a parsed YAML tree.
 *
 * @param  array<mixed>  $node
 * @return list<string>
 */
function addonFieldReferencesIn(array $node): array
{
    $found = [];

    foreach ($node as $key => $value) {
        if ($key === 'field' && \is_string($value)) {
            $found[] = $value;
        } elseif (\is_array($value)) {
            array_push($found, ...addonFieldReferencesIn($value));
        }
    }

    return $found;
}

/**
 * The top-level field handles an installed add-on fieldset defines.
 *
 * @return list<string>
 */
function addonFieldsetHandles(string $package, string $fieldset): array
{
    $path = base_path("vendor/uams-web/{$package}/resources/fieldsets/{$fieldset}.yaml");

    if (! is_file($path)) {
        return [];
    }

    $parsed = Yaml::parseFile($path);
    $fields = \is_array($parsed) ? ($parsed['fields'] ?? []) : [];
    $handles = [];

    foreach (\is_array($fields) ? $fields : [] as $row) {
        if (\is_array($row) && \is_string($row['handle'] ?? null)) {
            $handles[] = $row['handle'];
        }
    }

    return $handles;
}

it('resolves every add-on field reference in the site to a field the installed add-on defines', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path(), FilesystemIterator::SKIP_DOTS));
    $checked = 0;
    $unresolved = [];

    foreach ($files as $file) {
        /** @var SplFileInfo $file */
        if ($file->getExtension() !== 'yaml') {
            continue;
        }

        $parsed = Yaml::parseFile($file->getPathname());

        if (! \is_array($parsed)) {
            continue;
        }

        foreach (addonFieldReferencesIn($parsed) as $reference) {
            if (preg_match('/^(aether-[a-z-]+)::([a-z0-9_]+)\.([a-z0-9_]+)$/', $reference, $match) !== 1) {
                continue;
            }

            $checked++;

            if (! \in_array($match[3], addonFieldsetHandles($match[1], $match[2]), true)) {
                $unresolved[] = str_replace('\\', '/', substr($file->getPathname(), \strlen(base_path()) + 1)).': '.$reference;
            }
        }
    }

    // The site holds well over a hundred such references; a count near zero
    // means the walk read nothing, not that everything resolves.
    expect($checked)->toBeGreaterThan(100)
        ->and($unresolved)->toBe([]);
})->coversNothing();
