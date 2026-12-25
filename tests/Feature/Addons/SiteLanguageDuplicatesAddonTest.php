<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

/*
 * A language string copied into the site from an add-on drifts: the two wordings diverge and
 * nothing says so (#2125). #2124 removed 102 such copies from `fieldtypes.php`, one of which
 * had already drifted. This fails when a key in the site's `lang/vendor/statamic/en/*.php` or
 * `lang/en.json` also exists in the same file of an installed `uams-web/aether-*` add-on,
 * whether the two values match or differ.
 *
 * Keys are compared by file and dotted key, not by namespace: an add-on loads its strings
 * under its own slug, so a site copy is never what the add-on reads, and a copy that matches
 * today is the one that drifts tomorrow.
 *
 * A deliberate override goes in `siteLanguageDuplicateAllowList()`, keyed `<file>.<key>`
 * (`en.json.<key>` for JSON strings), with the reason it is kept.
 *
 * @command php artisan test --compact tests/Feature/Addons/SiteLanguageDuplicatesAddonTest.php
 */

/**
 * Site language keys that deliberately repeat an add-on's, each with the reason it is kept.
 *
 * @return array<string, string>
 */
function siteLanguageDuplicateAllowList(): array
{
    return [
        'validation.url_box_shared_static.audio' => "Kept until #2326 removes the host's video and Box rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_box_shared_static.base' => "Kept until #2326 removes the host's video and Box rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_box_shared_static.video' => "Kept until #2326 removes the host's video and Box rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.atom.atom_namespace' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.atom.not_accessible' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.atom.required_elements' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.atom.root_feed' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.rss.channel_elements' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.rss.not_accessible' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.rss.root_rss' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.rss.rss_1_0_elements' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_feed.valid' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_video.uams' => "Kept until #2326 removes the host's video and Box rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_video.vimeo' => "Kept until #2326 removes the host's video and Box rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.url_video.youtube' => "Kept until #2326 removes the host's video and Box rules and their language lines; the add-on (#2325) ships the same key.",
        'validation.xml_valid' => "Kept until #2327 removes the host's feed rules and their language lines; the add-on (#2325) ships the same key.",
    ];
}

/**
 * Every string in one PHP language file or JSON language file, keyed by its dotted key.
 *
 * @return array<string, mixed>
 */
function siteLanguageDuplicateStrings(string $path): array
{
    if (str_ends_with($path, '.json')) {
        $strings = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        throw_unless(is_array($strings), RuntimeException::class, "{$path} is not a JSON object");

        // JSON keys are whole sentences and may contain dots, so they are not flattened
        /** @var array<string, mixed> */
        return $strings;
    }

    $strings = require $path;
    throw_unless(is_array($strings), RuntimeException::class, "{$path} does not return an array");

    /** @var array<string, mixed> */
    return Arr::dot($strings);
}

/**
 * The language files of one tree, keyed by file name (`fieldtypes`, `en.json`).
 *
 * @return array<string, string>
 */
function siteLanguageDuplicateFiles(string $directory): array
{
    $files = [];
    foreach (glob("{$directory}/en/*.php") ?: [] as $path) {
        $files[basename($path, '.php')] = $path;
    }

    $json = "{$directory}/en.json";
    if (is_file($json)) {
        $files['en.json'] = $json;
    }

    return $files;
}

/**
 * Compare the site's language keys with every installed `aether-*` add-on's.
 *
 * An add-on's strings are read from `lang/`, or from `resources/lang/` when it has no
 * `lang/`, the same choice Statamic's add-on provider makes when it loads them.
 *
 * @param  array<string, string>  $allowList
 * @return array{findings: list<string>, siteKeys: int, addonFiles: int}
 */
function siteLanguageDuplicateFindings(string $siteLang, string $vendor, array $allowList): array
{
    $site = [];
    foreach (siteLanguageDuplicateFiles("{$siteLang}/vendor/statamic") as $name => $path) {
        $site[$name] = siteLanguageDuplicateStrings($path);
    }
    if (is_file("{$siteLang}/en.json")) {
        $site['en.json'] = siteLanguageDuplicateStrings("{$siteLang}/en.json");
    }

    $findings = [];
    foreach ($allowList as $entry => $reason) {
        if (trim($reason) === '') {
            $findings[] = "allow-list entry {$entry} has no reason";
        }
    }

    $duplicates = [];
    $addonFiles = 0;
    foreach (glob("{$vendor}/uams-web/aether-*", GLOB_ONLYDIR) ?: [] as $package) {
        $directory = is_dir("{$package}/lang") ? "{$package}/lang" : "{$package}/resources/lang";
        foreach (siteLanguageDuplicateFiles($directory) as $name => $path) {
            $addonFiles++;
            foreach (array_keys(array_intersect_key(siteLanguageDuplicateStrings($path), $site[$name] ?? [])) as $key) {
                $entry = "{$name}.{$key}";
                $duplicates[$entry] = true;
                if (! array_key_exists($entry, $allowList)) {
                    $findings[] = "{$entry} is also shipped by ".basename($package);
                }
            }
        }
    }

    foreach (array_keys($allowList) as $entry) {
        if (! isset($duplicates[$entry])) {
            $findings[] = "allow-list entry {$entry} no longer duplicates an add-on key";
        }
    }

    return [
        'findings' => $findings,
        'siteKeys' => array_sum(array_map(count(...), $site)),
        'addonFiles' => $addonFiles,
    ];
}

/**
 * The fixture trees this test has written, so `afterEach` can remove them.
 *
 * @return list<string> Every root recorded so far; with `$drain`, the list is then emptied.
 */
function siteLanguageDuplicateFixtureRoots(?string $root = null, bool $drain = false): array
{
    /** @var list<string> $roots */
    static $roots = [];
    if ($root !== null) {
        $roots[] = $root;
    }
    $recorded = $roots;
    if ($drain) {
        $roots = [];
    }

    return $recorded;
}

/**
 * A disposable site and vendor tree with one add-on, for exercising the comparison.
 *
 * @param  array<string, array<string, mixed>>  $siteFiles  File name => strings.
 * @param  array<string, array<string, mixed>>  $addonFiles  File name => strings.
 * @return array{lang: string, vendor: string}
 */
function siteLanguageDuplicateFixture(array $siteFiles, array $addonFiles, string $addonLangDirectory = 'lang'): array
{
    $root = sys_get_temp_dir().'/site-lang-duplicates-'.bin2hex(random_bytes(6));
    siteLanguageDuplicateFixtureRoots($root);
    $write = function (string $directory, array $files): void {
        File::ensureDirectoryExists("{$directory}/en");
        foreach ($files as $name => $strings) {
            $name === 'en.json'
                ? File::put("{$directory}/en.json", json_encode($strings, JSON_THROW_ON_ERROR))
                : File::put("{$directory}/en/{$name}.php", '<?php return '.var_export($strings, true).';');
        }
    };

    $siteJson = Arr::pull($siteFiles, 'en.json');
    $write("{$root}/lang/vendor/statamic", $siteFiles);
    if ($siteJson !== null) {
        File::put("{$root}/lang/en.json", json_encode($siteJson, JSON_THROW_ON_ERROR));
    }
    $write("{$root}/vendor/uams-web/aether-enterprise/{$addonLangDirectory}", $addonFiles);

    return ['lang' => "{$root}/lang", 'vendor' => "{$root}/vendor"];
}

afterEach(function (): void {
    foreach (siteLanguageDuplicateFixtureRoots(drain: true) as $root) {
        File::deleteDirectory($root);
    }
});

it('finds no site language key that an installed add-on also ships', function (): void {
    $result = siteLanguageDuplicateFindings(lang_path(), base_path('vendor'), siteLanguageDuplicateAllowList());

    // Both sides were read, so a wrong path cannot pass as an empty comparison
    expect($result['siteKeys'])->toBeGreaterThan(0)
        ->and($result['addonFiles'])->toBeGreaterThan(0)
        ->and($result['findings'])->toBe([]);
})->coversNothing();

it('gives every allow-list entry a reason', function (): void {
    $withoutReason = array_keys(array_filter(
        siteLanguageDuplicateAllowList(),
        fn (string $reason): bool => trim($reason) === '',
    ));

    expect($withoutReason)->toBe([]);
})->coversNothing();

it('fails on a planted duplicate, whether the wording matches or differs', function (string $siteWording): void {
    $tree = siteLanguageDuplicateFixture(
        ['fieldtypes' => ['gps' => ['title' => $siteWording], 'site_only' => 'Bridge']],
        ['fieldtypes' => ['gps' => ['title' => 'GPS']]],
    );

    expect(siteLanguageDuplicateFindings($tree['lang'], $tree['vendor'], [])['findings'])
        ->toBe(['fieldtypes.gps.title is also shipped by aether-enterprise']);
})->with(['same wording' => 'GPS', 'drifted wording' => 'GPS coordinates'])->coversNothing();

it('passes once the planted duplicate is removed', function (): void {
    $tree = siteLanguageDuplicateFixture(
        ['fieldtypes' => ['site_only' => 'Bridge']],
        ['fieldtypes' => ['gps' => ['title' => 'GPS']]],
    );

    expect(siteLanguageDuplicateFindings($tree['lang'], $tree['vendor'], []))
        ->toBe(['findings' => [], 'siteKeys' => 1, 'addonFiles' => 1]);
})->coversNothing();

it('reads an add-on from resources/lang when it has no lang directory', function (): void {
    $tree = siteLanguageDuplicateFixture(
        ['validation' => ['latitude' => 'Not a latitude.']],
        ['validation' => ['latitude' => 'Not a latitude.']],
        'resources/lang',
    );

    expect(siteLanguageDuplicateFindings($tree['lang'], $tree['vendor'], [])['findings'])
        ->toBe(['validation.latitude is also shipped by aether-enterprise']);
})->coversNothing();

it('compares JSON strings by their whole key', function (): void {
    $tree = siteLanguageDuplicateFixture(
        ['en.json' => ['Beam me up.' => 'Beam me up.', 'Hailing frequencies' => 'Open']],
        ['en.json' => ['Beam me up.' => 'Energize.']],
    );

    expect(siteLanguageDuplicateFindings($tree['lang'], $tree['vendor'], [])['findings'])
        ->toBe(['en.json.Beam me up. is also shipped by aether-enterprise']);
})->coversNothing();

it('accepts an allowed duplicate only with a reason, and reports a stale entry', function (): void {
    $tree = siteLanguageDuplicateFixture(
        ['fieldtypes' => ['gps' => ['title' => 'GPS']]],
        ['fieldtypes' => ['gps' => ['title' => 'GPS']]],
    );

    expect(siteLanguageDuplicateFindings($tree['lang'], $tree['vendor'], ['fieldtypes.gps.title' => 'Kept for the Control Panel search index.'])['findings'])
        ->toBe([])
        ->and(siteLanguageDuplicateFindings($tree['lang'], $tree['vendor'], ['fieldtypes.gps.title' => ' '])['findings'])
        ->toBe(['allow-list entry fieldtypes.gps.title has no reason'])
        ->and(siteLanguageDuplicateFindings($tree['lang'], $tree['vendor'], ['fieldtypes.gps.title' => 'Kept.', 'fieldtypes.warp' => 'Kept.'])['findings'])
        ->toBe(['allow-list entry fieldtypes.warp no longer duplicates an add-on key']);
})->coversNothing();
