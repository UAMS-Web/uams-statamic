<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\Support\ContentSubmodule;
use Tests\Support\ThrowawayRoot;
use Tests\TestCase;

/**
 * No stored entry carries a Markdown body after its front matter (UAMS-Web/uams-statamic#1811).
 *
 * Statamic stores the text after an entry file's closing `---` as the entry's
 * `content` value, as a plain string. Every blueprint here that has a `content`
 * field makes it Bard, and the templates loop it as a list of blocks
 * (`{{ content scope="block" }}`), so a body reaches them as a string and the
 * `scope` modifier throws. `/health` returned 500 for exactly that reason: its
 * entry carried a four-line note as a body. When this was written, that entry
 * was the only one of 1,271 with a body, so the rule takes no exceptions.
 *
 * Reads the files rather than the Stache, because a body is a property of the
 * file and the Stache folds it into `content` where it cannot be told from a
 * Bard value. Only `.md` files can carry a body; `.yaml` entries cannot.
 *
 * @command  php artisan test --compact tests/Feature/Content/EntryMarkdownBodyTest.php
 */
uses(TestCase::class);

/**
 * The entry files under a directory whose text after the front matter is not blank.
 *
 * Splits the file the way Statamic's front-matter parser does (`Statamic\Yaml\Yaml::parse()`):
 * on the first newline followed by `---`, then trims the start of what follows.
 *
 * @param  string  $directory  The collections directory to scan.
 * @return list<string> Paths relative to the directory, with forward slashes.
 */
function entryFilesWithMarkdownBody(string $directory): array
{
    /** @var list<string> $withBody */
    $withBody = [];

    foreach (File::allFiles($directory) as $file) {
        // Only Markdown entry files hold a body.
        if ($file->getExtension() !== 'md') {
            continue;
        }

        // A file with no front matter is all body to Statamic.
        $contents = $file->getContents();
        if (! str_starts_with($contents, '---')) {
            $withBody[] = str_replace('\\', '/', $file->getRelativePathname());

            continue;
        }

        // The text after the closing delimiter, as the parser reads it.
        $parts = preg_split("/\n---/", $contents, 2);
        $body = is_array($parts) && isset($parts[1]) ? $parts[1] : '';

        // The closing delimiter's own line ends at the first newline.
        $newline = strpos($body, "\n");
        $after = $newline === false ? '' : substr($body, $newline + 1);

        if (trim($after) !== '') {
            $withBody[] = str_replace('\\', '/', $file->getRelativePathname());
        }
    }

    sort($withBody);

    return $withBody;
}

it('stores no entry with a Markdown body', function (): void {
    if (! ContentSubmodule::isInitialized()) {
        ContentSubmodule::reportMissing('content collections');
    }

    $directory = ContentSubmodule::collectionsPath();

    // Positive floor: the scan reads real entries, so an empty result means something.
    $scanned = collect(File::allFiles($directory))->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'md')->count();
    expect($scanned)->toBeGreaterThan(1000);

    expect(entryFilesWithMarkdownBody($directory))->toBe([]);
});

it('finds a planted body and passes a clean entry', function (): void {
    $root = storage_path('framework/testing/entry-markdown-body/'.ThrowawayRoot::segment());
    File::deleteDirectory($root);

    try {
        $front = "---\nid: 1701\nblueprint: basic_page\ntitle: 'Bridge'\n---\n";

        // Clean: front matter only, with and without trailing blank lines, in both line endings.
        File::ensureDirectoryExists($root.'/pages/default');
        File::put($root.'/pages/default/clean.md', $front);
        File::put($root.'/pages/default/clean-blank.md', $front."\n  \n");
        File::put($root.'/pages/default/clean-crlf.md', str_replace("\n", "\r\n", $front));

        // A YAML entry is never read for a body.
        File::put($root.'/pages/default/ignored.yaml', "title: Spock\n---\nnot a body\n");

        // Planted: a body, in each line ending, and a file with no front matter.
        File::put($root.'/pages/default/body.md', $front."Captain's log, Montgomery Scott reporting.\n");
        File::put($root.'/pages/default/body-crlf.md', str_replace("\n", "\r\n", $front."James Kirk\n"));
        File::put($root.'/pages/default/no-front-matter.md', "Leonard McCoy\n");

        expect(entryFilesWithMarkdownBody($root))->toBe([
            'pages/default/body-crlf.md',
            'pages/default/body.md',
            'pages/default/no-front-matter.md',
        ]);
    } finally {
        File::deleteDirectory($root);
    }
});
