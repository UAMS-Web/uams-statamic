<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Sites\Site as CmsSite;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The health sites print their own structured data
 * (UAMS-Web/uams-statamic#2852).
 *
 * Every site under `/health/` needs schema site defaults, and the health home
 * page describes UAMS Health with its address, appointments contact point and
 * the site's search action.
 *
 * @command  php artisan test --compact tests/Feature/HealthSiteJsonLdTest.php
 */
uses(TestCase::class);

beforeEach(function (): void {
    useProductionJsonLdFragmentCacheRegime();
});

/**
 * Entry id of the health site's home page.
 */
const HEALTH_HOME_ENTRY_ID = 'caae3df2-1f38-465f-b6e7-2a4d5b4f812f';

it('gives every site under /health/ schema defaults that point at real entries', function (): void {
    /** @var array{site_defaults: array<string, array{enabled?: bool, subject_entry?: string, website_entry?: string, webpage_entry?: string}>} $config */
    $config = Yaml::parseFile(resource_path('addons/schema-templates.yaml'));
    $defaults = $config['site_defaults'];

    /** @var Collection<string, CmsSite> $sites */
    $sites = Site::all();
    $healthSites = $sites
        ->filter(function (CmsSite $site): bool {
            $url = $site->absoluteUrl();

            return is_string($url) && str_starts_with(parse_url($url, PHP_URL_PATH).'/', '/health/');
        })
        ->keys()
        ->all();

    Assert::assertContains('health', $healthSites);
    Assert::assertGreaterThan(1, count($healthSites));

    foreach ($healthSites as $handle) {
        Assert::assertTrue($defaults[$handle]['enabled'] ?? false, "No enabled schema defaults for {$handle}.");

        foreach (['subject_entry', 'website_entry', 'webpage_entry'] as $slot) {
            Assert::assertNotNull(EntryFacade::find($defaults[$handle][$slot] ?? ''), "{$handle} {$slot} is not an entry.");
        }
    }
});

it('describes UAMS Health and the website on the health home page', function (): void {
    $home = EntryFacade::find(HEALTH_HOME_ENTRY_ID);
    Assert::assertInstanceOf(Entry::class, $home);
    $url = $home->absoluteUrl();
    Assert::assertIsString($url);

    $html = (string) $this->get($url)->assertOk()->getContent();
    Assert::assertSame(1, preg_match('/<script[^>]*application\/ld\+json[^>]*>(.*?)<\/script>/is', $html, $matches));

    $jsonLd = $matches[1] ?? '';
    /** @var array{'@graph': list<array{'@type': string|list<string>}>} $graph */
    $graph = json_decode(trim($jsonLd), true, 512, JSON_THROW_ON_ERROR);
    /** @var Collection<string, array{name: string, address: array{streetAddress: string}, contactPoint: array{telephone: string, contactType: string}, potentialAction: array{'@type': string, target: string}}> $nodes */
    $nodes = collect($graph['@graph'])->keyBy(fn (array $node): string => implode(',', (array) $node['@type']));

    // The organization is the health system, not the university
    $organization = $nodes->get('MedicalOrganization');
    Assert::assertNotNull($organization);
    Assert::assertSame("UAMS\u{00A0}Health", $organization['name']);
    Assert::assertSame('4301 West Markham Street', $organization['address']['streetAddress']);
    Assert::assertSame('+15016868000', $organization['contactPoint']['telephone']);
    Assert::assertSame('patient appointments', $organization['contactPoint']['contactType']);

    // The website is the health site, with its search action
    $website = $nodes->get('WebSite');
    Assert::assertNotNull($website);
    Assert::assertSame('UAMS Health', $website['name']);
    Assert::assertSame('SearchAction', $website['potentialAction']['@type']);
    Assert::assertStringContainsString('/search?q={search_term_string}', $website['potentialAction']['target']);

    // The breadcrumb list stays with the breadcrumb template's microdata
    Assert::assertStringNotContainsString('BreadcrumbList', $jsonLd);
});
