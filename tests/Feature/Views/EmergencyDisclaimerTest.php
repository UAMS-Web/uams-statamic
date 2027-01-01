<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The shared 911 emergency-disclaimer partial (UAMS-Web/uams-statamic-archive#1466) and its placement above each
 * Find-a-Doc directory listing — patient-safety parity with the legacy WordPress
 * Find-a-Doc archives, which carried a "call 911" banner above every listing. The
 * areas-of-expertise archive never carried the banner and is intentionally excluded.
 */
it('renders the shared 911 emergency disclaimer with the call-911 guidance', function (): void {
    $html = (string) Antlers::parse('{{ partial:components/emergency_disclaimer_911 }}', []);

    expect($html)->toContain('911')
        ->and($html)->toContain('emergency')
        ->and($html)->toContain('href="tel:911"')
        ->and($html)->toContain('role="note"')
        // Centered, as on uamshealth.com
        ->and($html)->toContain('class="emergency-disclaimer alert alert-danger text-center"');
});

it('includes the 911 disclaimer above the listing on each Find-a-Doc directory index', function (string $index, string $listing, string $results): void {
    // The index renders the listing partial, and the listing partial carries the disclaimer.
    expect(File::get(servedResourcePath("views/{$index}")))->toContain('partial:'.$listing);

    $src = File::get(servedResourcePath('views/'.str_replace('/listing', '/_listing', $listing).'.antlers.html'));

    // The disclaimer is included via the single shared partial (not duplicated copy)...
    expect($src)->toContain('partial:components/emergency_disclaimer_911');

    // ...and sits ABOVE the results (parity: patients saw it before them).
    /** @var int<0, max> $listingPosition */
    $listingPosition = strpos($src, $results);

    expect(strpos($src, 'emergency_disclaimer_911'))
        ->toBeLessThan($listingPosition);
})->with([
    'clinical locations' => ['clinical_locations/index.antlers.html', 'clinical_locations/listing', 'partial:clinical_locations/list_body'],
    'clinical resources' => ['clinical_resources/index.antlers.html', 'clinical_resources/listing', 'partial:clinical_resources/row'],
    'provider directory (people mount)' => ['people/provider/index.antlers.html', 'people/provider/listing', '{{ providers }}'],
]);

it('does not add the 911 disclaimer to the areas-of-expertise archive (out of scope)', function (): void {
    $src = File::get(servedResourcePath('views/clinical_expertise/index.antlers.html'));

    expect($src)->not->toContain('emergency_disclaimer_911');
});
