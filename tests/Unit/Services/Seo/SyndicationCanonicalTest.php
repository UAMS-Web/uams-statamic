<?php

declare(strict_types=1);

use App\Services\Seo\SyndicationCanonical;
use Statamic\Fields\Value;

covers(SyndicationCanonical::class);

/**
 * The canonical URL a syndicated clinical resource takes from its external source
 * (UAMS-Web/uams-statamic-archive#1099), registered on `uams-web/aether-seo`'s canonical URL
 * (UAMS-Web/uams-statamic#2323).
 *
 * @command  php artisan test --compact tests/Unit/Services/Seo/SyndicationCanonicalTest.php
 */
it('names the trimmed syndication URL of a syndicated page', function (mixed $query, mixed $url): void {
    expect((new SyndicationCanonical)->resolve(['syndication_query' => $query, 'syndication_url' => $url]))
        ->toBe('https://starfleet.example/sickbay');
})->with([
    'plain values' => [true, 'https://starfleet.example/sickbay'],
    'surrounding whitespace' => [true, "  https://starfleet.example/sickbay\n"],
    'augmented values' => [new Value(true), new Value('https://starfleet.example/sickbay')],
]);

it('names no URL for a page that is not syndicated', function (array $context): void {
    expect((new SyndicationCanonical)->resolve($context))->toBeNull();
})->with([
    'syndication off' => [['syndication_query' => false, 'syndication_url' => 'https://starfleet.example/sickbay']],
    'syndication unset' => [['syndication_url' => 'https://starfleet.example/sickbay']],
    'no URL' => [['syndication_query' => true]],
    'an empty URL' => [['syndication_query' => true, 'syndication_url' => '']],
    'a blank URL' => [['syndication_query' => true, 'syndication_url' => '   ']],
    'a URL that is not a string' => [['syndication_query' => true, 'syndication_url' => ['https://starfleet.example/sickbay']]],
]);
