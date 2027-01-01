<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Antlers;
use Tests\Concerns\RequiresContentSubmodule;
use Tests\TestCase;

uses(TestCase::class, RequiresContentSubmodule::class);

/**
 * Feature coverage for the clinical_resources index (UAMS-Web/uams-statamic-archive#576) and show (UAMS-Web/uams-statamic-archive#577)
 * templates.
 *
 * Cards and related-entity lists render from entry scope, so they are exercised
 * hermetically. The listing query and the show template's type/syndication
 * branching are asserted against template source, with the NCI-embed
 * verbatim-rendering requirement (UAMS-Web/uams-statamic-archive#799) proven directly through the raw modifier.
 *
 * @command  php artisan test --compact tests/Feature/ClinicalResourcesTemplatesTest.php
 */

/**
 * Render the clinical resource card partial with the given entry scope.
 *
 * @param  array<string, mixed>  $resource
 */
function renderResourceCard(array $resource): string
{
    return (string) Antlers::parse('{{ partial:clinical_resources/card }}', $resource);
}

it('renders a clinical resource card with type label, image, and description', function (): void {
    $html = renderResourceCard([
        'title' => 'Managing Diabetes',
        'url' => '/health/clinical-resource/managing-diabetes',
        'blueprint' => 'article',
        'cover_image_query' => true,
        'featured_image_16_9' => [['url' => '/img/diabetes.jpg', 'alt' => 'Chart']],
        'cover_image_alt_text_override' => null,
        'alt' => 'Chart',
        'intro' => 'What every patient should know.',
    ]);

    expect($html)
        ->toContain('Article')
        ->toContain('Managing Diabetes')
        ->toContain('What every patient should know.')
        ->toContain('<img src="/img/diabetes.jpg"')
        ->toContain('href="/health/clinical-resource/managing-diabetes"');
});

it('labels a document resource and uses its description when there is no intro', function (): void {
    $html = renderResourceCard([
        'title' => 'Intake Forms',
        'url' => '/health/clinical-resource/intake-forms',
        'blueprint' => 'document',
        'cover_image_query' => false,
        'intro' => null,
        'documents_description' => 'Forms to complete before your visit.',
    ]);

    expect($html)
        ->toContain('Document')
        ->toContain('Forms to complete before your visit.');
    expect($html)->not->toContain('<img');
});

it('escapes the editor-controlled title in the card content and aria-label (no XSS breakout)', function (): void {
    $html = renderResourceCard([
        'title' => '<script>alert(1)</script>"quote',
        'url' => '/x',
        'blueprint' => 'article',
    ]);

    expect($html)
        // The h2 content is escaped (was rendered raw), and the quote is encoded in
        // both the content and the aria-label (no attribute breakout).
        ->not->toContain('<script>alert(1)</script>')
        ->toContain('&lt;script&gt;')
        ->toContain('&quot;quote');
});

it('escapes the image alt (override or asset) in the card (no attribute XSS)', function (): void {
    $html = renderResourceCard([
        'title' => 'Managing Diabetes',
        'url' => '/x',
        'blueprint' => 'article',
        'cover_image_query' => true,
        'featured_image_16_9' => [['url' => '/img/x.jpg', 'alt' => '"><img src=x onerror=alert(1)>']],
    ]);

    expect($html)
        ->not->toContain('"><img src=x onerror=alert(1)>')
        ->toContain('&lt;img src=x onerror=alert(1)&gt;');
});

it('wires the resources listing query, scopes, empty state, and pagination', function (): void {
    $template = File::get(servedResourcePath('views/clinical_resources/_listing.antlers.html'));

    expect($template)
        ->toContain('collection:clinical_resources')
        // The add-on's filter scope, then the site's publish-dependency exclusion
        // (UAMS-Web/uams-statamic-archive#1593), so a suppressed dependent never renders here, then the
        // add-on's editors-only spotlight exclusion.
        ->toContain('query_scope="clinical_resources_archive_filter|exclude_suppressed_dependents|hide_editors_only_spotlights"')
        ->toContain('paginate="10"')
        ->toContain('resources-empty')
        ->toContain('paginate:total_pages > 1')
        // The paginator emits a bare `&` between query params, invalid in an href.
        ->toContain('paginate:prev_page | entities')
        ->toContain('paginate:next_page | entities');
});

it('passes every query parameter the list reads to the scope, and offers the way back out', function (): void {
    $template = File::get(servedResourcePath('views/clinical_resources/_listing.antlers.html'));

    foreach (['q', 'provider', 'location', 'type', 'expertise', 'condition', 'treatment'] as $parameter) {
        expect($template)->toContain(':'.$parameter.'="get:'.$parameter.'"');
    }

    expect($template)
        ->toContain('clinical_resource_facets')
        // Filter links are built from the archive root, not `current_url`, which on
        // page 2 carries the page number and would strand the reader there.
        ->toContain('$archive_url = url ?? current_url')
        ->toContain('<a href="{{ $archive_url }}" class="resources-filter-reset">Show all clinical resources</a>');
});

it('says whether nothing matched the filters or there is nothing to list (#1692)', function (): void {
    $template = File::get(servedResourcePath('views/clinical_resources/_listing.antlers.html'));

    expect($template)
        ->toContain('No clinical resources match these filters.')
        ->toContain('No clinical resources found.');
});

it('renders a syndicated NCI embed verbatim — markup and scripts intact', function (): void {
    // The NCI embed is operator-controlled `code` (set only by trusted CP
    // editors) and must render exactly as imported so the widget script runs;
    // UAMS-Web/uams-statamic-archive#799 forbids routing it through Bard or a sanitizer.
    $embed = '<div class="nci-widget" data-id="x"></div><script src="https://www.cancer.gov/w.js"></script>';

    $html = (string) Antlers::parse('{{ nci_embed | raw }}', ['nci_embed' => $embed]);

    expect($html)
        ->toContain('<div class="nci-widget" data-id="x"></div>')
        ->toContain('<script src="https://www.cancer.gov/w.js"></script>');
    expect($html)->not->toContain('&lt;script');
});

it('gates the verbatim NCI embed on the syndication flag in the show template', function (): void {
    $show = File::get(servedResourcePath('views/clinical_resources/show.antlers.html'));

    expect($show)
        ->toContain('{{ if syndication_query && nci_embed }}')
        ->toContain('{{ nci_embed | raw }}')
        // Type-specific bodies and the related-entities section.
        ->toContain("blueprint == 'article'")
        ->toContain("blueprint == 'document'")
        ->toContain('partial:clinical_resources/segments')
        ->toContain('partial:clinical_resources/related');
});

it('renders a related-entity list with guarded links, and nothing when empty', function (): void {
    $withEntries = (string) Antlers::parse(
        '{{ partial:clinical_resources/related_list :entries="entries" heading="Related Providers" }}',
        ['entries' => [
            ['title' => 'Dr. Smith', 'url' => '/provider/smith'],
            ['title' => 'Dr. Jones', 'url' => null],
        ]],
    );

    expect($withEntries)
        ->toContain('Related Providers')
        ->toContain('<a href="/provider/smith">Dr. Smith</a>')
        // No URL → plain text, no anchor.
        ->toContain('Dr. Jones');
    expect($withEntries)->not->toContain('href="">');

    $empty = (string) Antlers::parse(
        '{{ partial:clinical_resources/related_list :entries="entries" heading="Related Providers" }}',
        ['entries' => []],
    );

    expect(trim($empty))->toBe('');
});

it('renders the resources listing structure without error against real content', function (): void {
    $this->requireContentCollection('clinical_resources');

    $html = (string) Antlers::parse('{{ partial:clinical_resources/listing }}', []);

    expect($html)->toContain('resource-list')->toContain('id="resources-filter"');
    expect($html)->not->toContain('{{');
});
