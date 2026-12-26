<?php

declare(strict_types=1);

use App\Providers\SearchServiceProvider;
use App\Search\Loupe\SiteFilteredLoupeIndex;
use App\Search\PrivateEntryVisibility;
use App\Search\SecurityHeadersResponseAllowance;
use App\Search\SubjectSiteTree;
use Daun\StatamicLoupe\Loupe\Index as LoupeIndex;
use Illuminate\Contracts\Foundation\Application;
use Statamic\Search\Searchables\Providers;
use Tests\TestCase;
use UAMSWeb\Aether\Clinical\Search\AreaOfExpertiseSectionProvider;
use UAMSWeb\Aether\Clinical\Search\AreaOfExpertiseSuggestionPresenter;
use UAMSWeb\Aether\Clinical\Search\HidesEditorsOnlySpotlightSuggestions;
use UAMSWeb\Aether\MultisiteIdentities\Support\SiteTreeCache;
use UAMSWeb\Aether\Search\Contracts\EntryVisibility;
use UAMSWeb\Aether\Search\Contracts\ResponseAllowance;
use UAMSWeb\Aether\Search\Contracts\SiteTree;
use UAMSWeb\Aether\Search\Contracts\SuggestionPresenter;

uses(TestCase::class);

covers(SearchServiceProvider::class);

/**
 * Feature tests for `SearchServiceProvider`: the four container bindings that hand three
 * `aether-search` contracts and the `loupe` index their application implementations, and the
 * request-scoped multisite tree (#480). The suggestion presenter and the Area of Expertise
 * section searchable provider are registered by `aether-clinical` (#1612); the last two tests
 * check that the booted site still has both.
 *
 * The bindings are pinned twice. Against a mocked application, `register()` must bind exactly
 * these four pairs and scope the tree; against the booted application, the three contracts must
 * resolve to the application classes rather than the `bindIf` defaults `aether-search` falls
 * back to.
 *
 * @command  php artisan test --compact tests/Feature/Providers/SearchServiceProviderTest.php
 */
it('binds three aether-search contracts and the loupe index to the application classes, and scopes the tree', function (): void {
    $app = Mockery::mock(Application::class);
    $app->expects('bind')->with(EntryVisibility::class, PrivateEntryVisibility::class);
    $app->expects('bind')->with(ResponseAllowance::class, SecurityHeadersResponseAllowance::class);
    $app->expects('bind')->with(SiteTree::class, SubjectSiteTree::class);
    $app->expects('bind')->with(LoupeIndex::class, SiteFilteredLoupeIndex::class);
    $app->expects('scoped')->with(SiteTreeCache::class);

    (new SearchServiceProvider($app))->register();
});

it('resolves each aether-search contract to the application class, not the package default', function (): void {
    // aether-clinical wraps the visibility rule to hide editors-only spotlight suggestions;
    // the rule it wraps is still the application's
    $visibility = app(EntryVisibility::class);

    expect($visibility::class)->toBe(HidesEditorsOnlySpotlightSuggestions::class)
        ->and(get_debug_type((new ReflectionProperty($visibility, 'inner'))->getValue($visibility)))->toBe(PrivateEntryVisibility::class)
        ->and(app(ResponseAllowance::class)::class)->toBe(SecurityHeadersResponseAllowance::class)
        ->and(app(SiteTree::class)::class)->toBe(SubjectSiteTree::class);
});

it('resolves the suggestion presenter to the Area of Expertise presenter aether-clinical binds', function (): void {
    // aether-clinical binds it with bindIf while registering, ahead of aether-search's own default
    expect(app(SuggestionPresenter::class)::class)
        ->toBe(AreaOfExpertiseSuggestionPresenter::class);
});

it('has the Area of Expertise section searchable provider aether-clinical registers', function (): void {
    expect(app(Providers::class)->providers()->get(AreaOfExpertiseSectionProvider::handle()))
        ->toBeInstanceOf(AreaOfExpertiseSectionProvider::class);
});
