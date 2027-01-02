<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Statamic\Facades\Collection;
use Statamic\Facades\Search;
use Statamic\Facades\Site;
use Statamic\Search\Index;
use Statamic\Search\QueryBuilder as SearchQueryBuilder;
use Statamic\Sites\Site as SiteObject;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;
use UAMSWeb\Aether\Search\Contracts\SiteTree;
use UAMSWeb\Aether\Search\Support\FlatSiteTree;
use UAMSWeb\Aether\Search\Tags\AetherSearch;

// cspell:ignore gcse searchresults
uses(TestCase::class);

/**
 * The scope choice on `/search` (UAMS-Web/uams-statamic#413), over the real
 * `resources/sites.yaml`: a sub-site offers "This site" and "All of <root site's
 * name>", and the root site offers only its one wide scope, labeled "This site"
 * since `uams-web/aether-search` 0.3.1 (#665). Which hits each scope returns is
 * covered by `SiteSearchScopeResultsTest`.
 *
 * These cases pin the flat contract, so they bind the add-on's flat site tree: with
 * the `content/` submodule present, `health` is a search tier and its "This site"
 * covers its subtree (#480), which `SiteSearchTierTest` covers.
 *
 * @covers \UAMSWeb\Aether\Search\Tags\AetherSearch
 *
 * @command  php artisan test --compact tests/Feature/Search/SiteSearchScopeTest.php
 */
beforeEach(function (): void {
    app()->instance(SiteTree::class, new FlatSiteTree);
});

/**
 * Render the search page as a reader on a site sees it.
 *
 * @param  array<array-key, mixed>  $get  The query string.
 */
function renderScopedSearch(string $site, array $get = []): string
{
    Site::setCurrent($site);
    stubEmptySearchIndex();

    return renderAetherSearchPage($get);
}

/**
 * The scope links in a rendered page, as `label => href`.
 *
 * @return array<string, string>
 */
function scopeLinks(string $html): array
{
    preg_match('#<nav class="[^"]*site-search-scopes.*?</nav>#s', $html, $nav);
    preg_match_all('#<a class="nav-link[^"]*" href="([^"]*)"[^>]*>([^<]+)</a>#', $nav[0] ?? '', $links, PREG_SET_ORDER);

    $found = [];
    foreach ($links as $link) {
        $found[$link[2]] = $link[1];
    }

    return $found;
}

/**
 * The label a sub-site gives its wide scope, "All of <root site's name>", as
 * `scopeLinks()` reads it out of the page. The root site labels the same scope
 * "This site" (#665).
 */
function allOfRootSiteLabel(): string
{
    return 'All of '.mustBeString(mustBe(SiteObject::class, Site::default(), 'the root site')->name(), 'root site name');
}

/**
 * Render a search with results through an empty stubbed index, and report the page
 * and the site values the search tag narrowed to.
 *
 * @param  array<string, string>  $get  The query string.
 * @return array{html: string, sites: list<mixed>}
 */
function searchThroughPage(string $site, array $get): array
{
    /** @var ArrayObject<int, mixed> $sites */
    $sites = new ArrayObject;

    $index = Mockery::mock(Index::class);
    $index->shouldReceive('name')->andReturn('default');
    $index->shouldReceive('ensureExists')->andReturnSelf();
    $index->shouldReceive('extraAugmentedResultData')->andReturn([]);
    $index->shouldReceive('search')->andReturnUsing(function (string $query) use ($index, $sites): SearchQueryBuilder {
        $builder = new class($index, $sites) extends SearchQueryBuilder
        {
            /**
             * @param  ArrayObject<int, mixed>  $sites
             */
            public function __construct(Index $index, private readonly ArrayObject $sites)
            {
                parent::__construct($index);
            }

            /**
             * @return list<array{reference: string, search_score: int}>
             */
            public function getSearchResults(mixed $query): array
            {
                return [];
            }

            /**
             * @param  string  $column
             * @param  array<int, mixed>  $values
             * @param  string  $boolean
             */
            public function whereIn($column, $values, $boolean = 'and'): static
            {
                if ($column === 'site') {
                    $this->sites->append($values);
                }

                parent::whereIn($column, $values, $boolean);

                return $this;
            }
        };
        $builder->query($query);

        return $builder;
    });
    Search::shouldReceive('index')->andReturn($index);

    Site::setCurrent($site);

    return ['html' => renderAetherSearchPage($get), 'sites' => array_values($sites->getArrayCopy())];
}

it('offers only all of the root site on the root site, as the default', function (): void {
    expect((new AetherSearch)->active())->toBe('all');

    $html = renderScopedSearch('default', ['q' => 'kirk']);

    expect(scopeLinks($html))->toBe(['This site' => '/search?q=kirk&amp;index=default'])
        ->and($html)->toMatch('#aria-current="page">This site</a>#');
});

it('offers this site by default and all of the root site on a sub-site', function (): void {
    $html = renderScopedSearch('health', ['q' => 'kirk', 'index' => 'clinical_locations']);

    expect(scopeLinks($html))->toBe([
        'This site' => '/health/search?q=kirk&amp;index=clinical_locations',
        allOfRootSiteLabel() => '/health/search?q=kirk&amp;index=clinical_locations&amp;scope=all',
    ])->and($html)->toMatch('#aria-current="page">This site</a>#');
});

it('keeps the chosen scope in the tabs, the form and the type-ahead links on a sub-site', function (): void {
    $html = renderScopedSearch('health', ['q' => 'kirk', 'scope' => 'all']);

    expect($html)
        ->toMatch('#aria-current="page">'.preg_quote(allOfRootSiteLabel(), '#').'</a>#')
        ->toContain('href="/health/search?q=kirk&amp;index=people&amp;scope=all"')
        ->toContain('action="/health/search"')
        ->toContain('<input type="hidden" name="scope" value="all">')
        ->toContain('data-search-path="/health/search" data-site="health" data-scope="all"');
});

it('falls back to the default for a scope the site does not offer', function (array $scope): void {
    Site::setCurrent('health');

    app()->instance('request', Request::create('/health/search', 'GET', ['scope' => $scope['value']]));

    expect((new AetherSearch)->active())->toBe('site');

    expect(scopeLinks(renderScopedSearch('health', ['q' => 'kirk', 'scope' => $scope['value']]))['This site'])
        ->toBe('/health/search?q=kirk&amp;index=default');
})->with([
    'unknown' => [['value' => 'everywhere']],
    'empty' => [['value' => '']],
    'upper case' => [['value' => 'ALL']],
    'an array' => [['value' => ['all']]],
    'markup' => [['value' => '"><script>alert(1)</script>']],
]);

it('searches the site the scope names', function (string $site, array $get, array $sites): void {
    expect(searchThroughPage($site, ['q' => 'kirk'] + $get)['sites'])->toBe($sites);
})->with([
    'a sub-site by default' => ['health', [], [['health']]],
    'a sub-site at the wide scope' => ['health', ['scope' => 'all'], []],
    'a sub-site with an unknown scope' => ['health', ['scope' => 'everywhere'], [['health']]],
    'the root site' => ['default', [], []],
]);

it('offers the wider scope from the empty state of the page on this site alone', function (): void {
    $wider = '<a href="/health/search?q=kirk&amp;index=clinical_locations&amp;scope=all">search all of '
        .e(mustBeString(mustBe(SiteObject::class, Site::default(), 'the root site')->name(), 'root site name')).'</a>';

    expect(searchThroughPage('health', ['q' => 'kirk', 'index' => 'clinical_locations'])['html'])->toContain($wider)
        ->and(searchThroughPage('health', ['q' => 'kirk', 'index' => 'clinical_locations', 'scope' => 'all'])['html'])->not->toContain('search all of')
        ->and(searchThroughPage('default', ['q' => 'kirk', 'index' => 'clinical_locations'])['html'])->not->toContain('search all of');
});

it('searches every site from a knowledge base, whatever the scope says, and offers no scope', function (array $get): void {
    $page = searchThroughPage('health', ['q' => 'kirk', 'index' => 'knowledge_bases', 'kb_scope' => 'kb-root'] + $get);

    expect($page['sites'])->toBe([])
        ->and($page['html'])->not->toContain('search all of')
        ->and($page['html'])->not->toContain('scope=all');
})->with([
    'no scope' => [[]],
    'a wide scope' => [['scope' => 'all']],
    'this site' => [['scope' => 'site']],
]);

it('never reflects a hand-edited scope into the page', function (): void {
    expect(renderScopedSearch('health', ['q' => 'kirk', 'scope' => '"><script>alert(1)</script>']))
        ->not->toContain('<script>alert(1)');
});

it('ignores the scope on the root site, which has only one', function (): void {
    $html = renderScopedSearch('default', ['q' => 'kirk', 'scope' => 'site']);

    expect(scopeLinks($html))->toBe(['This site' => '/search?q=kirk&amp;index=default'])
        ->and($html)->not->toContain('name="scope"');
});

it('leaves knowledge-base search scoped to its subtree, with no scope choice', function (): void {
    $html = renderScopedSearch('health', ['q' => 'kirk', 'index' => 'knowledge_bases', 'kb_scope' => 'kb-root', 'scope' => 'all']);

    expect($html)->not->toContain('site-search-scopes')
        ->and($html)->not->toContain('name="scope"');
});

it('serves the search page under a sub-site prefix, as that site', function (): void {
    if (! Collection::findByHandle('pages')) {
        ContentSubmodule::reportMissing('the layout render');
    }

    // The page would otherwise search this process's real `default` index, which an
    // earlier test in the same worker can leave as an empty file, as
    // `NavExcludesNonPublicEntriesTest` does; Comb then throws `Empty haystack` (#552).
    // The test asserts the layout, not the hits, as `SiteSearchTabsTest` does.
    stubEmptySearchIndex();

    /** @var TestCase $test */
    $test = $this->withoutVite();

    /** @var string $html */
    $html = $test->get('/health/search?q=kirk')->assertOk()->getContent();

    expect(scopeLinks($html))->toHaveKey('This site')
        ->and($html)->toContain('href="/health/search/" title="Search"')
        ->and($html)->toContain('action="/health/search"');
});

it('resolves each site to its own search path', function (): void {
    Site::setCurrent('default');

    expect((new AetherSearch)->path())->toBe('/search');

    Site::setCurrent('health');

    expect((new AetherSearch)->path())->toBe('/health/search');
});

it('offers all UAMS websites on every site once a Google search engine is configured', function (): void {
    config(['aether-search.external.providers.google.engine_id' => 'engine:one']);

    expect(scopeLinks(renderScopedSearch('default', ['q' => 'kirk'])))->toBe([
        'This site' => '/search?q=kirk&amp;index=default',
        'All UAMS websites' => '/search?q=kirk&amp;index=default&amp;scope=google',
    ])->and(scopeLinks(renderScopedSearch('health', ['q' => 'kirk'])))->toBe([
        'This site' => '/health/search?q=kirk&amp;index=default',
        allOfRootSiteLabel() => '/health/search?q=kirk&amp;index=default&amp;scope=all',
        'All UAMS websites' => '/health/search?q=kirk&amp;index=default&amp;scope=google',
    ]);
});

it('does not offer all UAMS websites without an engine ID, even when the URL asks', function (mixed $engine): void {
    config(['aether-search.external.providers.google.engine_id' => $engine]);

    $html = renderScopedSearch('health', ['scope' => 'google']);

    expect(scopeLinks($html))->not->toHaveKey('All UAMS websites')
        ->and($html)->toMatch('#aria-current="page">This site</a>#')
        ->and($html)->not->toContain('cse.google.com');
})->with([
    'none' => [null],
    'empty' => [''],
    'blank' => ['  '],
]);

it('shows Google results in place of the site results and hides the type tabs', function (): void {
    config(['aether-search.external.providers.google.engine_id' => 'engine:one']);
    Search::shouldReceive('index')->never();

    $html = renderScopedSearch('health', ['q' => 'kirk', 'scope' => 'google']);

    expect($html)
        ->toContain('src="https://cse.google.com/cse.js?cx=engine%3Aone"')
        ->toContain('<div class="gcse-searchresults-only" data-queryParameterName="q"></div>')
        ->toContain('Search results for&nbsp;&ldquo;kirk&rdquo;')
        ->toContain('<input type="hidden" name="scope" value="google">')
        ->toMatch('#aria-current="page">All UAMS websites</a>#')
        ->not->toContain('site-search-tabs mx-auto');
});

it('loads Google only on that scope, and only with a query to search', function (array $get): void {
    config(['aether-search.external.providers.google.engine_id' => 'engine:one']);

    expect(renderScopedSearch('health', $get))->not->toContain('cse.google.com');
})->with([
    'the scope with no query' => [['scope' => 'google']],
    'an array query' => [['q' => ['kirk'], 'scope' => 'google']],
    'knowledge-base search' => [['q' => 'kirk', 'scope' => 'google', 'index' => 'knowledge_bases', 'kb_scope' => 'root']],
]);

it('keeps Google out of the site scopes', function (string $scope): void {
    config(['aether-search.external.providers.google.engine_id' => 'engine:one']);

    expect(searchThroughPage('health', ['q' => 'kirk', 'scope' => $scope])['html'])
        ->not->toContain('cse.google.com')
        ->toContain('site-search-tabs mx-auto');
})->with(['site', 'all']);

it('widens the content security policy for Google results and for no other search', function (): void {
    config(['aether-search.external.providers.google.engine_id' => 'engine:one']);

    // The page's `get` values are not hydrated from a test request, so the render is
    // run inside the middleware rather than through the route.
    $policyFor = function (array $get): string {
        $request = Request::create('/health/search', 'GET', $get);
        app()->instance('request', $request);
        Site::setCurrent('health');

        // Rendered on this request, which is the one the allowance is recorded on
        $response = app(SecurityHeaders::class)->handle(
            $request,
            fn (): Response => new Response(view('aether-search::index')->render())
        );

        return (string) $response->headers->get('Content-Security-Policy-Report-Only');
    };

    expect($policyFor(['q' => 'kirk', 'scope' => 'google']))->toContain('https://cse.google.com')
        ->and($policyFor(['scope' => 'google']))->not->toContain('https://cse.google.com');
});

it('searches the site when the URL asks for Google and no engine is configured', function (): void {
    config(['aether-search.external.providers.google.engine_id' => null]);

    expect(searchThroughPage('health', ['q' => 'kirk', 'scope' => 'google'])['html'])
        ->not->toContain('cse.google.com')
        ->toContain('site-search-tabs mx-auto');
});

it('does not describe the type tabs before a Google search', function (): void {
    config(['aether-search.external.providers.google.engine_id' => 'engine:one']);

    expect(renderScopedSearch('health', ['scope' => 'google']))
        ->toContain('Enter a search term above to get started.')
        ->not->toContain('You can search people');
});
