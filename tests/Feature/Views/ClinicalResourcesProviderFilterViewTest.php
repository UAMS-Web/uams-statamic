<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;

/**
 * The clinical provider lens's "more resources" CTA, which opens the resource list
 * filtered to the provider (UAMS-Web/uams-statamic-archive#1692).
 *
 * Plain-array fixtures: the scope's own behavior is covered by
 * `ClinicalResourcesForProviderTest`, the URL by
 * `ProviderResourcesArchiveUrlResolverTest`, and the filter on the list itself by
 * `ClinicalResourcesArchiveFilterTest`. What these pin is the markup.
 *
 * @command php artisan test --compact tests/Feature/Views/ClinicalResourcesProviderFilterViewTest.php
 */
uses(TestCase::class);

/**
 * Render the clinical provider lens's resources section with the given scope.
 *
 * @param  array<string, mixed>  $scope
 */
function renderProviderResourcesSection(array $scope = []): string
{
    return (string) Antlers::parse('{{ partial:people/provider/profile }}', $scope + [
        'title' => 'Leonard McCoy',
        'display_name_full_with_credentials' => ['text' => 'Leonard McCoy, M.D.'],
        'display_name_short_with_prefix' => ['text' => 'Dr. McCoy'],
        // The link to the full list follows more than the four resources shown.
        'clinical_resources' => array_map(
            static fn (int $number): array => ['id' => "guide-{$number}", 'title' => "Guide {$number}", 'url' => "/health/clinical-resource/guide-{$number}"],
            range(1, 5),
        ),
    ]);
}

it('renders the more-resources CTA pointing at the filtered archive', function (): void {
    $html = renderProviderResourcesSection([
        'provider_resources_url' => '/health/clinical-resource?provider=mccoy',
    ]);

    expect($html)->toContain('provider-resources-more')
        ->and($html)->toContain('href="/health/clinical-resource?provider=mccoy"')
        ->and($html)->toContain('Want to find more resources related to Dr. McCoy?')
        ->and($html)->toContain('aria-label="View the full list of clinical resources related to Dr. McCoy">View the Full List</a>');
});

it('renders no CTA when every resource is already shown', function (): void {
    $html = renderProviderResourcesSection([
        'provider_resources_url' => '/health/clinical-resource?provider=mccoy',
        'clinical_resources' => array_map(
            static fn (int $number): array => ['id' => "guide-{$number}", 'title' => "Guide {$number}", 'url' => "/health/clinical-resource/guide-{$number}"],
            range(1, 4),
        ),
    ]);

    expect($html)->toContain('profile-resources')
        ->and($html)->not->toContain('provider-resources-more');
});

it('renders no CTA when there is no archive to link to', function (): void {
    // An unmounted collection or an unpublished landing resolves to '' — no link
    // beats a link to a 404, the same call UAMS-Web/uams-statamic-archive#1684 made before the filter existed.
    $html = renderProviderResourcesSection(['provider_resources_url' => '']);

    expect($html)->toContain('profile-resources')
        ->and($html)->not->toContain('provider-resources-more');
});

it('renders no resources section, and so no CTA, for a provider with no resources', function (): void {
    $html = (string) Antlers::parse('{{ partial:people/provider/profile }}', [
        'title' => 'Leonard McCoy',
        'display_name_full_with_credentials' => ['text' => 'Leonard McCoy, M.D.'],
        'display_name_short_with_prefix' => ['text' => 'Dr. McCoy'],
        'clinical_resources' => [],
        'provider_resources_url' => '/health/clinical-resource?provider=mccoy',
    ]);

    expect($html)->not->toContain('profile-resources')
        ->and($html)->not->toContain('provider-resources-more');
});

it('escapes the provider name in the CTA label', function (): void {
    $html = renderProviderResourcesSection([
        'provider_resources_url' => '/health/clinical-resource?provider=mccoy',
        'display_name_short_with_prefix' => ['text' => 'Dr. McCoy<svg/onload=alert(1)>'],
    ]);

    expect($html)->toContain('provider-resources-more')
        ->and($html)->not->toContain('<svg/onload');
});
