<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Statamic\Facades\Collection;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\User;
use Tests\TestCase;

use function Pest\Laravel\actingAs;

uses(TestCase::class);

/**
 * Every site under `/cancer/` is set up the same way (#2685). A site that is
 * missing from one of these files still loads, and its editors only find out
 * when a collection or a setting is not there.
 *
 * @command php artisan test --compact tests/Feature/Content/CancerSitesTest.php
 */

/**
 * The handles of the sites under `/cancer/`, without the institute's own site.
 *
 * @return list<string>
 */
function cancerSubsites(): array
{
    $handles = [];

    foreach (mustBe(Illuminate\Support\Collection::class, Site::all(), 'the sites') as $site) {
        $site = mustBe(Statamic\Sites\Site::class, $site, 'a site');

        if (preg_match('#/cancer/.+#', mustBeString($site->url(), 'the site URL')) === 1) {
            $handles[] = mustBeString($site->handle(), 'the site handle');
        }
    }

    return $handles;
}

/**
 * The cancer sites that a collection or a taxonomy does not list.
 *
 * @return list<string>
 */
function cancerSubsitesMissingFrom(mixed $sites): array
{
    $listed = mustBe(Illuminate\Support\Collection::class, $sites, 'the listed sites')->all();

    return array_values(array_filter(cancerSubsites(), fn (string $site): bool => ! in_array($site, $listed, true)));
}

it('defines the Arkansas Rural Community Health Study site', function (): void {
    $site = mustBe(Statamic\Sites\Site::class, Site::get('cancer_arch'), 'cancer_arch');

    expect($site->name())->toBe('Arkansas Rural Community Health Study')
        ->and($site->url())->toEndWith('/cancer/arch')
        ->and($site->locale())->toBe('en_us')
        ->and(cancerSubsites())->toContain('cancer_arch', 'cancer_education');
})->coversNothing();

it('lists every cancer site in the collections they share', function (string $handle): void {
    $collection = mustBe(Statamic\Entries\Collection::class, Collection::findByHandle($handle), $handle);

    expect(cancerSubsitesMissingFrom($collection->sites()))->toBe([]);
})->with(['calculators', 'knowledge_bases', 'logo_list_items', 'pages', 'posts', 'tables'])->coversNothing();

it('lists every cancer site in the taxonomy they share', function (): void {
    $taxonomy = mustBe(Statamic\Taxonomies\Taxonomy::class, Taxonomy::findByHandle('boilerplates'), 'boilerplates');

    expect(cancerSubsitesMissingFrom($taxonomy->sites()))->toBe([]);
})->coversNothing();

it('gives every cancer site the same origin in each global', function (string $handle, ?string $origin): void {
    $global = mustBe(Statamic\Globals\GlobalSet::class, GlobalSet::findByHandle($handle), $handle);
    $origins = mustBe(Illuminate\Support\Collection::class, $global->origins(), 'the origins')->all();

    foreach (cancerSubsites() as $site) {
        expect($origins)->toHaveKey($site)
            ->and($origins[$site])->toBe($origin);
    }
})->with([
    ['uams_multisite_settings', 'cancer'],
    ['seo', 'default'],
    ['redirects', null],
])->coversNothing();

it('opens the pages of the new site in the Control Panel', function (): void {
    $user = mustBe(Statamic\Auth\File\User::class, User::make(), 'the user');
    $user->id('cancer-sites-test');
    $user->email('cancer-sites@example.test');
    $user->makeSuper();

    actingAs(mustBe(Authenticatable::class, $user, 'the user'))
        ->withSession(['statamic.cp.selected-site' => 'cancer_arch'])
        ->get(mustBeString(cp_route('collections.show', 'pages'), 'the pages route'))
        ->assertOk()
        ->assertSee('Arkansas Rural Community Health Study');
})->coversNothing();
