<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteModel;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Tests for resources/views/sets/_table.antlers.html (Bard table set). Guards the
 * `{{ if $table_data }}` gate that decides whether any `<table>` is emitted: the
 * set's manual rows live under `table_data`; content keyed under the legacy `table`
 * handle leaves `table_data` empty and renders nothing (the bug fixed in UAMS-Web/uams-statamic-archive#934).
 * Antlers template partial — no mutable PHP surface.
 *
 * @command php artisan test --compact tests/Feature/Views/TableSetPartialTest.php
 */
it('renders a populated table from table_data with the first row promoted to a header', function (): void {
    $out = (string) Antlers::parse('{{ partial:sets/table }}', [
        'create_query' => 'manual',
        'align' => 'alignwide',
        'striped' => true,
        'first_row_headers' => true,
        'first_column_headers' => false,
        'last_row_footers' => false,
        'table_data' => [
            ['cells' => ['Type of Program', 'Description', 'Start Date', 'Primary Clinical Site']],
            ['cells' => ['Internal Medicine', 'Three-year program; eight residents per year, 24 total', 'Jul 1, 2023', 'Washington Regional']],
        ],
    ], true);

    expect($out)->toContain('<table');
    expect($out)->toContain('<thead>');
    expect($out)->toContain('<th scope="col">Type of Program</th>');
    expect($out)->toContain('<tbody>');
    expect($out)->toContain('Internal Medicine');
});

it('centers the text of every cell only where the table asks for it', function (array $setting, bool $centered): void {
    // The setting is the tables add-on's; the page builder prints it (UAMS-Web/aether-page-builder#289).
    $out = (string) Antlers::parse('{{ partial:sets/table }}', [
        'create_query' => 'manual',
        'first_row_headers' => false,
        'table_data' => [
            ['cells' => ['Monday', '8 a.m. to 5 p.m.']],
        ],
        ...$setting,
    ], true);

    preg_match('/<table\s+class="([^"]*)"/', $out, $table);

    expect(str_contains($table[1] ?? '', 'text-center'))->toBe($centered)
        ->and($out)->toContain('Monday');
})->with([
    'saved as on' => [['center_cells' => true], true],
    'saved as off' => [['center_cells' => false], false],
    'never saved' => [[], false],
]);

it('renders a cell entry link as the entry URL, never the statamic:// reference (#518)', function (): void {
    // The add-on's `sanitize_table_cell` resolves the reference from v0.2.0
    // (UAMS-Web/aether-tables#53); before that the sanitizer dropped the
    // unknown scheme and the link rendered with no target.
    if (! ContentSubmodule::isInitialized()) {
        ContentSubmodule::reportMissing('a published page to link to from a table cell');
    }

    // A published page with a URL in the current site: the resolver links only those (#1567)
    [$id, $url] = tableLinkPage(inCurrentSite: true);

    $out = (string) Antlers::parse('{{ partial:sets/table }}', [
        'create_query' => 'manual',
        'first_row_headers' => false,
        'table_data' => [
            ['cells' => ['<a href="statamic://entry::'.$id.'">Read more</a>']],
        ],
    ], true);

    expect($out)->toContain('href="'.e($url).'"');
    expect($out)->toContain('Read more');
    expect($out)->not->toContain('statamic://');
});

it('drops a cell entry link to a page outside the current site (#1567)', function (): void {
    // The resolver localizes the entry to the current site and drops a link it cannot
    // localize. A page from another site, picked by the case above when the Stache
    // listed one first, is what left the rendered table without its link (#1567).
    if (! ContentSubmodule::isInitialized()) {
        ContentSubmodule::reportMissing('a published page in another site to link to from a table cell');
    }

    [$id, $url] = tableLinkPage(inCurrentSite: false);

    $out = (string) Antlers::parse('{{ partial:sets/table }}', [
        'create_query' => 'manual',
        'first_row_headers' => false,
        'table_data' => [
            ['cells' => ['<a href="statamic://entry::'.$id.'">Read more</a>']],
        ],
    ], true);

    expect($out)->not->toContain('href="'.e($url).'"');
    expect($out)->toContain('Read more');
    expect($out)->not->toContain('statamic://');
});

it('renders nothing when table_data is empty', function (): void {
    $out = (string) Antlers::parse('{{ partial:sets/table }}', [
        'create_query' => 'manual',
        'first_row_headers' => true,
        'table_data' => [],
    ], true);

    expect($out)->not->toContain('<table');
});

/**
 * Pick a published `pages` entry with a URL, in the current site or outside it.
 *
 * The candidates are sorted by id, so the pick does not depend on the order the
 * Stache lists entries in, which differs between platforms and parallel workers (#1567).
 *
 * @param  bool  $inCurrentSite  Whether the page must belong to the current site.
 * @return array{0: string, 1: string} The entry id and its URL.
 */
function tableLinkPage(bool $inCurrentSite): array
{
    // Read the current site once, as the resolver does
    $site = mustBe(SiteModel::class, Site::current(), 'the current site')->handle();

    /** @var iterable<Statamic\Entries\Entry> $candidates */
    $candidates = Entry::whereCollection('pages');

    // Collect every published page with a URL on the requested side of the site boundary
    $matches = [];
    foreach ($candidates as $candidate) {
        $candidateUrl = $candidate->url();
        $candidateId = $candidate->id();
        if ($candidate->published()
            && ($candidate->locale() === $site) === $inCurrentSite
            && is_string($candidateUrl) && $candidateUrl !== ''
            && is_string($candidateId)) {
            $matches[$candidateId] = $candidateUrl;
        }
    }

    // Take the lowest id, so every platform and worker picks the same page
    ksort($matches, SORT_STRING);
    foreach ($matches as $id => $url) {
        return [$id, $url];
    }

    throw new RuntimeException('No published page with a URL '.($inCurrentSite ? 'in' : 'outside').' the current site to link to.');
}
