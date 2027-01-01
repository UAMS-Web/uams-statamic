<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Antlers;
use Statamic\Facades\Asset;
use Statamic\Facades\Entry;
use Statamic\Facades\Term;
use Tests\Support\SchemaFixtureStacheTestCase;

/**
 * The types of a person's node in the JSON-LD the layout prints (UAMS-Web/uams-statamic#2749): the clinical
 * provider profile adds `IndividualPhysician`, whatever the profession, and the person's other pages do not.
 *
 * Runs the layout's own `schema_ld_json` line over {@see SchemaFixtureStacheTestCase}'s Star-Trek graph, with the
 * person on the route and `people_lens` in the context, as the people add-on sets them.
 *
 * @command  php artisan test --compact tests/Feature/SchemaJsonLdProviderProfileTypeTest.php
 */
uses(SchemaFixtureStacheTestCase::class);

/** Leonard McCoy, a physician in the fixture graph. */
const PROFILE_TYPE_PERSON = 'aaaa1111-0000-4000-8000-000000000003';

beforeEach(function (): void {
    useProductionJsonLdFragmentCacheRegime();
    Asset::shouldReceive('find')->andReturn(null);
});

/**
 * The node the layout prints for the person a page shows.
 *
 * @param  string  $address  The page's path.
 * @param  string|null  $lens  The lens showing, or null for the person's own page.
 * @param  array<string, mixed>  $data  Stored values to give the person first.
 * @return array<string, mixed> The person's node.
 */
function profileTypeNode(string $address, ?string $lens, array $data = []): array
{
    /** @var EntryInstance $person */
    $person = Entry::find(PROFILE_TYPE_PERSON);
    $person->merge($data);
    $person->saveQuietly();

    // The configured address, so a path under /health/ is the health site's, as on the live site
    $url = rtrim(config()->string('app.url'), '/').$address;
    $request = Request::create($url, 'GET');
    $route = new Route('GET', ltrim($address, '/'), []);
    $route->bind($request);
    $route->setParameter('data', $person);
    $request->setRouteResolver(fn (): Route => $route);
    app()->instance('request', $request);

    $layout = (string) file_get_contents(resource_path('views/layout.antlers.html'));
    if (preg_match('/\{\{ schema_ld_json\b.*?\}\}/', $layout, $line) !== 1) {
        Assert::fail('The layout prints JSON-LD.');
    }

    $html = (string) Antlers::parse($line[0], ['permalink' => $url, ...($lens === null ? [] : ['people_lens' => $lens])], true);
    if (preg_match('/<script[^>]*>(.*?)<\/script>/s', $html, $script) !== 1) {
        Assert::fail('The page prints JSON-LD.');
    }

    /** @var array{'@graph': list<array<string, mixed>>} $document */
    $document = json_decode($script[1], true, 512, JSON_THROW_ON_ERROR);

    // The page's own node is the last one, after the subject, the site and the web page
    $nodes = $document['@graph'];
    $node = end($nodes);
    Assert::assertIsArray($node);
    Assert::assertSame('Leonard H. McCoy', data_get($node, 'name.0.textValue'), 'The last node is the person shown.');

    return $node;
}

it('adds the physician type on the clinical provider profile, whatever the profession', function (string $degree): void {
    /** @var Statamic\Taxonomies\Term $credential */
    $credential = Term::make('profile-type-degree');
    $credential->taxonomy('credentials');
    $credential->dataForLocale('default', ['title' => 'Degree', 'abbreviation' => ['text' => $degree]]);
    $credential->saveQuietly();

    $node = profileTypeNode('/health/provider/leonard-mccoy', 'provider', ['clinical_role_query' => true, 'credentials' => ['profile-type-degree']]);

    // The degree reached the data, so the two cases do differ
    expect(json_encode($node))->toContain($degree)
        ->and($node['@type'])->toBe(['Person', 'IndividualPhysician', 'WebPageElement']);
})->with(['a physician' => 'M.D.', 'a physical therapist' => 'D.P.T.'])->coversNothing();

it('leaves the physician type off every other page of the person', function (string $address, ?string $lens, array $data): void {
    /** @var array<string, mixed> $data */
    expect(profileTypeNode($address, $lens, $data)['@type'])->toBe(['Person', 'WebPageElement']);
})->with([
    'own page of a provider' => ['/people/leonard-mccoy', null, ['clinical_role_query' => true]],
    'own page of a person with no provider profile' => ['/people/leonard-mccoy', null, ['clinical_role_query' => false]],
    'academic' => ['/faculty/leonard-mccoy', 'academic', []],
    'institutional' => ['/staff/leonard-mccoy', 'institutional', []],
    'researcher' => ['/researcher/leonard-mccoy', 'researcher', []],
])->coversNothing();

it('changes only the type and the page address on the provider profile', function (): void {
    $own = profileTypeNode('/people/leonard-mccoy', null);
    $profile = profileTypeNode('/health/provider/leonard-mccoy', 'provider');

    $address = rtrim(config()->string('app.url'), '/').'/health/provider/leonard-mccoy';

    // An `@id` ends in a count of its template on the page, and the two pages' sites print different nodes before this one
    $uncounted = fn (array $node): string => (string) preg_replace('/(#[0-9a-f-]{36})-\d+"/', '$1"', json_encode($node, JSON_THROW_ON_ERROR));

    expect($profile['mainEntityOfPage'])->toBe($address)
        ->and($profile['url'])->toBe($address)
        ->and($uncounted([...$profile, '@type' => $own['@type'], 'mainEntityOfPage' => $own['mainEntityOfPage'], 'url' => $own['url']]))
        ->toBe($uncounted($own));
})->coversNothing();
