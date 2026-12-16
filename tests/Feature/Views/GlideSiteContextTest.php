<?php

declare(strict_types=1);

use App\Support\Statamic\RequestAwareSites;
use Illuminate\Http\Request;
use League\Glide\Urls\UrlBuilderFactory;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Facades\Site;
use Statamic\Imaging\GlideUrlBuilder;
use Statamic\Sites\Site as SiteModel;
use Tests\TestCase;

uses(TestCase::class);

covers(RequestAwareSites::class);

class GlideContextCountingSites extends RequestAwareSites
{
    public int $matches = 0;

    #[Override]
    public function findByUrl(mixed $url): ?SiteModel
    {
        $this->matches++;

        $site = parent::findByUrl($url);

        return $site === null ? null : mustBe(SiteModel::class, $site, 'the matched site');
    }
}

/**
 * @return array<string, array{name: string, url: string, locale: string}>
 */
function glideFixtureSites(): array
{
    return [
        'default' => ['name' => 'UAMS', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => '/health/', 'locale' => 'en_US'],
        'impact' => ['name' => 'AR-IMPACT', 'url' => '/health/ar-impact/', 'locale' => 'en_US'],
    ];
}

/**
 * @return list<string>
 */
function glideSiteCrops(string $sitePrefix): array
{
    $key = 'glide-context-signing-key';
    $container = new AssetContainer;
    $container->handle('images');

    $image = new Asset;
    $image->container($container);
    $image->path('fixture.jpg');

    $builder = new GlideUrlBuilder(['route' => '/img', 'key' => $key]);
    $signingBuilder = UrlBuilderFactory::create('/img', $key);
    $assetPath = 'asset/'.rtrim(strtr(base64_encode('images/fixture.jpg'), '+/', '-_'), '=').'/fixture.jpg';
    $sizes = [
        [576, 324], [1152, 648], [768, 432], [1536, 864], [992, 558], [1984, 1116],
        [1200, 675], [2400, 1350], [1500, 844], [3000, 1688], [1921, 1081], [3842, 2161],
        [2560, 1440], [5120, 2880],
    ];

    $urls = [];
    foreach ($sizes as [$width, $height]) {
        $params = ['w' => $width, 'h' => $height, 'fit' => 'crop-100-0'];
        $url = mustBeString($builder->build($image, $params), 'the Glide crop URL');
        expect($url)->toBe($sitePrefix.$signingBuilder->getUrl($assetPath, $params));
        $urls[] = $url;
    }

    return $urls;
}

beforeEach(function (): void {
    config(['app.url' => 'https://example.test']);

    $sites = new GlideContextCountingSites;

    $sites->setSites(glideFixtureSites());
    Site::swap($sites);
    $this->app->instance('request', Request::create('https://example.test/health/ar-impact/story'));
});

it('reuses the deepest site match while signing all fourteen crops', function (): void {
    $sites = mustBe(GlideContextCountingSites::class, Site::getFacadeRoot(), 'the instrumented site resolver');
    $first = glideSiteCrops('/health/ar-impact');

    expect(glideSiteCrops('/health/ar-impact'))->toBe($first)
        ->and($sites->matches)->toBe(1);
});

it('keeps the correct crop paths when a render switches and restores sites', function (): void {
    $sites = mustBe(GlideContextCountingSites::class, Site::getFacadeRoot(), 'the instrumented site resolver');
    $first = glideSiteCrops('/health/ar-impact');

    Site::setCurrent('health');
    glideSiteCrops('/health');
    Site::setCurrent('default');
    glideSiteCrops('');
    Site::setCurrent(null);

    expect(glideSiteCrops('/health/ar-impact'))->toBe($first)
        ->and($sites->matches)->toBe(1);
});

it('follows changes to the URL resolver and discards the match when the request changes', function (): void {
    $sites = mustBe(GlideContextCountingSites::class, Site::getFacadeRoot(), 'the instrumented site resolver');
    $effectiveUrl = 'https://example.test/health/story';
    $sites->resolveCurrentUrlUsing(static function () use (&$effectiveUrl): string {
        return $effectiveUrl;
    });

    glideSiteCrops('/health');
    $effectiveUrl = 'https://example.test/health/ar-impact/story';
    $nested = glideSiteCrops('/health/ar-impact');
    expect($sites->matches)->toBe(2);

    $this->app->instance('request', Request::create('https://example.test/health/ar-impact/next'));
    expect(glideSiteCrops('/health/ar-impact'))->toBe($nested)
        ->and($sites->matches)->toBe(3);
});

it('recomputes the match after a configured site URL changes or sites are reloaded', function (): void {
    $sites = mustBe(GlideContextCountingSites::class, Site::getFacadeRoot(), 'the instrumented site resolver');
    glideSiteCrops('/health/ar-impact');

    Site::setSiteValue('impact', 'url', '/health/impact-center/');
    glideSiteCrops('/health');

    Site::setSites(glideFixtureSites());
    glideSiteCrops('/health/ar-impact');

    expect($sites->matches)->toBe(3);
});
