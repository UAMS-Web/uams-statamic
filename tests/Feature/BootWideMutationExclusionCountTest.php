<?php

declare(strict_types=1);

/**
 * UAMS-Web/uams-statamic#1851: the full mutation pass leaves out the boot-wide code, the
 * lines that nearly every test executes because those tests declare no `covers()`. Each
 * exclusion is a `@pest-mutate-ignore` marker under `app/` whose reason line, directly
 * above it or above its owner line, names #1851. #255 adds `covers()` to the existing tests in batches and removes
 * each marker once tests name its class.
 *
 * This test pins how many such markers there are, and in how many files: a new exclusion
 * whose reason names `(#1851)` fails it, and so does a #255 batch that removes one without
 * lowering the count here. It does not see a marker whose reason is worded otherwise, or a
 * marker whose mutator list grows; the breadth baseline catches the second. It reads
 * source text only, so it needs no framework.
 *
 * @command  php artisan test --compact tests/Feature/BootWideMutationExclusionCountTest.php
 */

/** The number of #1851 exclusion markers under app/. Lower it as #255 removes them; never raise it. */
const BOOT_WIDE_EXCLUSION_MARKERS = 52;

/** The number of files under app/ that hold one or more of them. */
const BOOT_WIDE_EXCLUSION_FILES = 30;

/**
 * Every #1851 exclusion marker under app/, as path => number of markers.
 *
 * A marker counts when the line directly above it is a comment naming #1851, with at most
 * the marker's owner line between the two; a reason line with no marker under it fails the
 * test instead, since it excludes nothing.
 *
 * @return array{markers: array<string, int>, orphanedReasons: list<string>}
 */
function bootWideExclusionMarkers(string $appDirectory): array
{
    $markers = [];
    $orphanedReasons = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDirectory, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];
        $relative = 'app/'.str_replace('\\', '/', substr($file->getPathname(), strlen($appDirectory) + 1));

        foreach ($lines as $index => $line) {
            if (! str_starts_with(ltrim($line), '//') || ! str_contains($line, '(#1851)')) {
                continue;
            }

            $next = $index + 1;

            // `check-mutate-ignore.php` wants the owner directly above an added or edited marker
            if (str_starts_with(ltrim($lines[$next] ?? ''), '// owner: ')) {
                $next++;
            }

            if (str_starts_with(ltrim($lines[$next] ?? ''), '// @pest-mutate-ignore: ')) {
                $markers[$relative] = ($markers[$relative] ?? 0) + 1;
            } else {
                $orphanedReasons[] = $relative.':'.($index + 1);
            }
        }
    }

    ksort($markers);

    return ['markers' => $markers, 'orphanedReasons' => $orphanedReasons];
}

it('pins the number of boot-wide exclusion markers, so the list only moves on purpose', function (): void {
    ['markers' => $markers, 'orphanedReasons' => $orphanedReasons] = bootWideExclusionMarkers(dirname(__DIR__, 2).'/app');

    // A reason line naming #1851 with no marker under it excludes nothing.
    expect($orphanedReasons)->toBe([])
        // A higher count is a new exclusion; a lower one is a #255 batch that should lower the constant.
        ->and(array_sum($markers))->toBe(BOOT_WIDE_EXCLUSION_MARKERS)
        ->and(count($markers))->toBe(BOOT_WIDE_EXCLUSION_FILES);
})->coversNothing();

it('counts a marker under a #1851 reason and reports a reason with no marker', function (): void {
    $root = sys_get_temp_dir().'/boot-wide-exclusions-'.bin2hex(random_bytes(6));
    mkdir($root.'/Providers', 0777, true);
    file_put_contents($root.'/Providers/Counted.php', "<?php\n// Boot-wide (#1851).\n// @pest-mutate-ignore: TrueToFalse\nclass Counted {}\n// Boot-wide (#1851).\n// @pest-mutate-ignore: IfNegated\n");
    file_put_contents($root.'/Orphan.php', "<?php\n// Boot-wide (#1851).\nclass Orphan {}\n// An unrelated marker.\n// @pest-mutate-ignore: TrueToFalse\n");

    $result = bootWideExclusionMarkers($root);

    unlink($root.'/Providers/Counted.php');
    unlink($root.'/Orphan.php');
    rmdir($root.'/Providers');
    rmdir($root);

    expect($result['markers'])->toBe(['app/Providers/Counted.php' => 2])
        ->and($result['orphanedReasons'])->toBe(['app/Orphan.php:2']);
})->coversNothing();
