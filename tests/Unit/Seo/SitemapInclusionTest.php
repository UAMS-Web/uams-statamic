<?php

declare(strict_types=1);

use App\Services\ComputedFields\Registration\SitemapInclusionComputedsRegistrar as SitemapInclusion;

/**
 * The pure sitemap-inclusion predicates that keep non-public / non-routable /
 * orphaned entries out of the public XML sitemap and honor the per-entry
 * `include_in_xml_sitemap` editor toggle. Fully hermetic — no Statamic entry needed.
 *
 * - shouldIncludeInSitemap: the shared Editors Only/password/toggle gate (pages, posts,
 *   clinical_expertise).
 * - shouldIncludePerson: that gate plus the non-routable-profile exclusion (people).
 * - shouldIncludeKnowledgeBaseEntry: the orphaned-ancestor gate plus the toggle
 *   (knowledge_bases).
 *
 * Mutation: each covers the excluding branches, the strict `=== false` / `!== null`
 * comparisons (so they cannot weaken to `== false` / loose null checks), the
 * gate-wins-over-toggle interaction, and the default-include path.
 */

// -- shouldIncludeInSitemap (pages / posts / clinical_expertise) ---------------

it('includes a normal, not Editors Only, unprotected entry', function (mixed $editorsOnly, mixed $password): void {
    expect(SitemapInclusion::shouldIncludeInSitemap($editorsOnly, $password, null))->toBeTrue();
})->with([
    'switch off, not protected' => [false, false],
    'switch off, null protect' => [false, null],
    'no switch, no protect' => [null, null],
]);

it('excludes an Editors Only entry', function (): void {
    expect(SitemapInclusion::shouldIncludeInSitemap(true, false, null))->toBeFalse();
});

it('excludes a password-protected entry', function (mixed $password): void {
    expect(SitemapInclusion::shouldIncludeInSitemap(false, $password, null))->toBeFalse();
})->with([
    'boolean true' => [true],
    'truthy string' => ['1'],
]);

it('excludes a public entry the editor opted out of the sitemap', function (): void {
    expect(SitemapInclusion::shouldIncludeInSitemap(false, false, false))->toBeFalse();
});

it('keeps a public entry whose editor toggle is on, absent, or unaugmented', function (mixed $editorInclude): void {
    expect(SitemapInclusion::shouldIncludeInSitemap(false, false, $editorInclude))->toBeTrue();
})->with([
    'toggle on' => [true],
    'toggle absent (null)' => [null],
]);

it('lets the automatic gate win over an editor include=true', function (mixed $editorsOnly, mixed $password): void {
    // An editor cannot force a non-public URL into the sitemap: even with the
    // toggle explicitly on, an Editors Only or password-protected entry stays excluded.
    expect(SitemapInclusion::shouldIncludeInSitemap($editorsOnly, $password, true))->toBeFalse();
})->with([
    'Editors Only, toggle on' => [true, false],
    'password-protected, toggle on' => [false, true],
]);

// -- shouldIncludePerson (people) ----------------------------------------------

it('includes a routable, public person', function (mixed $profilePageQuery): void {
    // profile_page_query anything other than an explicit false stays routable.
    expect(SitemapInclusion::shouldIncludePerson(false, false, true, $profilePageQuery))->toBeTrue();
})->with([
    'profile query true' => [true],
    'profile query absent (null)' => [null],
]);

it('excludes a non-routable person even when public and opted in', function (): void {
    // profile_page_query === false → PersonEntry::route() returns null → no URI, so
    // the URL would 404. The routability gate wins over an editor include=true.
    expect(SitemapInclusion::shouldIncludePerson(false, false, true, false))->toBeFalse();
});

it('excludes an Editors Only or password-protected person (shared gate still applies)', function (mixed $editorsOnly, mixed $password): void {
    expect(SitemapInclusion::shouldIncludePerson($editorsOnly, $password, true, true))->toBeFalse();
})->with([
    'Editors Only' => [true, false],
    'password-protected' => [false, true],
]);

it('excludes a routable public person the editor opted out', function (): void {
    expect(SitemapInclusion::shouldIncludePerson(false, false, false, true))->toBeFalse();
});

// -- shouldIncludeKnowledgeBaseEntry (knowledge_bases) -------------------------

it('includes a knowledge_base entry with a fully published lineage', function (mixed $editorInclude): void {
    // A null orphaned-ancestor redirect URL means no ancestor is offline.
    expect(SitemapInclusion::shouldIncludeKnowledgeBaseEntry(null, $editorInclude))->toBeTrue();
})->with([
    'toggle on' => [true],
    'toggle absent (defaulted true)' => [null],
]);

it('excludes a knowledge_base entry orphaned by an unpublished ancestor', function (): void {
    // A non-null redirect URL means the entry redirects away — its own URL must not
    // be advertised. The orphan gate wins even with the editor toggle explicitly on.
    expect(SitemapInclusion::shouldIncludeKnowledgeBaseEntry('https://example.test/kb/parent', true))->toBeFalse();
});

it('excludes a non-orphaned knowledge_base entry the editor opted out', function (): void {
    expect(SitemapInclusion::shouldIncludeKnowledgeBaseEntry(null, false))->toBeFalse();
});
