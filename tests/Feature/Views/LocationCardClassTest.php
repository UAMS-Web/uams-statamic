<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Antlers;
use Tests\Support\ServedResources;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The location card's own class (UAMS-Web/uams-statamic#1602): `clinical_locations/_card` appends a
 * caller's `card_class` to its `div.card`, the related-locations section of a clinical resource
 * page passes `location-card`, and the Find-a-Doc stylesheet keys the card's layout rules to that
 * class instead of to a class on the list container.
 *
 * The source scans read every view the site serves, the `uams-web/aether-*` add-ons' included, as
 * `ServedResources` lists them (UAMS-Web/uams-statamic#1810).
 *
 * Rendered hermetically from synthetic data arrays. Each render appends a unique comment to bust
 * Antlers' parsed-document cache.
 *
 * @command  php artisan test --compact tests/Feature/Views/LocationCardClassTest.php
 */

/**
 * Render a template string with the given context.
 *
 * @param  string  $template  The Antlers template.
 * @param  array<string, mixed>  $context  The render context.
 * @return string The rendered markup.
 */
function renderLocationCardClass(string $template, array $context): string
{
    /** @var int $render */
    static $render = 0;
    $render++;

    return (string) Antlers::parse($template."\n{{# location-card-class-{$render} #}}", $context, true);
}

/**
 * One synthetic location entry.
 *
 * @return array<string, string> The entry's fields.
 */
function locationCardClassEntry(): array
{
    return ['title' => 'UAMS Medical Center', 'url' => '/location/medical-center'];
}

it('renders the card class alone when no card_class is passed', function (): void {
    $html = renderLocationCardClass('{{ partial:clinical_locations/card }}', locationCardClassEntry());

    expect($html)->toContain('<div class="card h-100">')
        ->and($html)->not->toContain('location-card');
});

it('appends a passed card_class to the card, escaped', function (): void {
    $plain = renderLocationCardClass('{{ partial:clinical_locations/card card_class="location-card" }}', locationCardClassEntry());
    $marked = renderLocationCardClass('{{ partial:clinical_locations/card :card_class="cls" }}', [
        ...locationCardClassEntry(),
        'cls' => 'x" onclick="alert(1)',
    ]);

    expect($plain)->toContain('<div class="card h-100 location-card">')
        ->and($marked)->toContain('<div class="card h-100 x&quot; onclick=&quot;alert(1)">')
        ->and($marked)->not->toContain('onclick="alert(1)"');
});

it("gives the related-location cards on a resource page their own class inside the WordPress page's container", function (): void {
    $html = renderLocationCardClass('{{ partial:clinical_resources/related }}', [
        'clinical_providers' => [],
        'clinical_locations' => [locationCardClassEntry()],
        'clinical_expertise' => [],
        'clinical_conditions' => [],
        'clinical_services' => [],
        'clinical_resources' => [],
    ]);

    expect($html)->toContain('<div class="card-list-container location-card-list-container">')
        ->and($html)->toContain('<div class="card h-100 location-card">');
});

/**
 * Every view the site serves that renders the location card, by its path from the project root.
 *
 * @return list<string>
 */
function locationCardCallers(): array
{
    $callers = [];

    foreach (ServedResources::viewDirectories() as $directory) {
        foreach (File::allFiles($directory) as $file) {
            if (preg_match('~(partial:|card=")clinical_locations/card\b~', $file->getContents()) === 1) {
                $callers[] = ServedResources::label($file->getPathname());
            }
        }
    }

    sort($callers);

    return $callers;
}

it('leaves the other location card callers without a card_class', function (string $view): void {
    $source = File::get(base_path($view));

    // Control: the scan reads the caller it names.
    expect($source)->toMatch('~(partial:|card=")clinical_locations/card\b~')
        ->and($source)->not->toContain('card_class');
})->with([
    'location listing' => 'vendor/uams-web/aether-clinical/resources/views/clinical_locations/_list_body.antlers.html',
    'child locations' => 'vendor/uams-web/aether-clinical/resources/views/clinical_locations/_child_locations.antlers.html',
    'search result card' => 'vendor/uams-web/aether-clinical/resources/search-views/cards/_clinical_locations.antlers.html',
]);

it('renders the provider profile location cards without a card_class', function (): void {
    $source = File::get(base_path('vendor/uams-web/aether-clinical/resources/views/people/provider/_profile.antlers.html'));

    // The profile names the card to the add-on's card list, so the scan below does not see it.
    expect($source)->toContain('card="clinical_locations/card"')
        ->and($source)->not->toContain('card_class');
});

it('names every location card caller the site serves', function (): void {
    // The callers above plus the two related-locations sections, which pass the class. A new
    // caller, in the site or in an add-on, fails here until it is added to one of the two.
    expect(locationCardCallers())->toBe([
        'vendor/uams-web/aether-clinical/resources/search-views/cards/_clinical_locations.antlers.html',
        'vendor/uams-web/aether-clinical/resources/views/clinical_expertise/_related.antlers.html',
        'vendor/uams-web/aether-clinical/resources/views/clinical_locations/_child_locations.antlers.html',
        'vendor/uams-web/aether-clinical/resources/views/clinical_locations/_list_body.antlers.html',
        'vendor/uams-web/aether-clinical/resources/views/clinical_resources/_related.antlers.html',
    ]);
});

it('keys the location card layout rules to the card class', function (): void {
    $scss = File::get(resource_path('scss/bootstrap/uamswp_find_a_doc/_locations-list.scss'));

    expect($scss)->toContain(".card-list-container {\n    .card-list {\n        .card.location-card {");
});
