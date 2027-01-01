<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignSource;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchState;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

use function Pest\Laravel\get;

/**
 * A sent campaign's archive page is shown inside this site's own layout (#2430): between its
 * header and footer, with the page's canonical link and OpenGraph tags in the head once each.
 *
 * Each case freezes a send as the add-on does, then asks for the page at its public address.
 *
 * @command php artisan test --compact tests/Feature/EmailBuilder/CampaignArchiveLayoutTest.php
 */
uses(StacheIsolatedTestCase::class);

const CAMPAIGN_ARCHIVE_ID = 'campaign-archive-probe';
const CAMPAIGN_ARCHIVE_DISK = 'campaign_archive_probe';

beforeEach(function (): void {
    config(['app.url' => 'http://localhost']);
    Site::setSites([
        'kirk' => ['name' => 'Kirk Health', 'url' => 'http://localhost/', 'locale' => 'en_US'],
        'spock' => ['name' => 'Spock & Sons College', 'url' => 'http://localhost/spock/', 'locale' => 'en_US'],
    ]);

    // The frozen sends go to a throwaway disk
    Storage::fake(CAMPAIGN_ARCHIVE_DISK);
    app()->instance(SendStore::class, new SendStore(Storage::disk(CAMPAIGN_ARCHIVE_DISK)));

    // The add-on makes its collection from the sites configured on first use, so ask it afresh
    app()->forgetInstance(CollectionRepository::class);
    Collection::clearResolvedInstance(CollectionRepository::class);

    // The layout's navigation reads the `pages` structure
    $pages = Collection::make('pages');
    $pages->title('Pages');
    $pages->sites(['kirk', 'spock']);
    $pages->routes('/{slug}');
    $pages->structureContents(['root' => true]);
    $pages->save();
});

/**
 * Freeze and dispatch a one-heading campaign from a site, and return its archive address.
 */
function campaignArchiveSend(string $site, string $subject): string
{
    $entry = Entry::make();
    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id(CAMPAIGN_ARCHIVE_ID);
    $entry->collection('campaigns');
    $entry->blueprint('newsletter');
    $entry->locale($site);
    $entry->slug(CAMPAIGN_ARCHIVE_ID);
    $entry->data(['title' => 'Internal campaign name', 'subject' => $subject]);
    $entry->saveQuietly();

    $template = app(EmailTemplateRegistry::class)->find('newsletter');
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException('The newsletter template is not registered.');
    }

    $url = 'http://localhost/'.($site === 'kirk' ? '' : $site.'/').'email-archive/'.CAMPAIGN_ARCHIVE_ID;
    $message = app(CampaignCompiler::class)->compileSource(new CampaignSource(
        $template,
        [['type' => 'email_heading', 'text' => 'All decks report ready', 'level' => 'h2']],
        new BrandValues('Kirk Health'),
        $subject,
        'Status of the refit',
        webVersion: $url,
    ));

    $store = app(SendStore::class);
    $store->freeze(
        new SendRecord('send-probe', 'Bridge report', $message, ['list-probe'], new Sender('Uhura', 'uhura@example.test', 'uhura@example.test')),
        CAMPAIGN_ARCHIVE_ID,
        $site,
        'sulu',
        'spock',
    );
    $store->dispatched('send-probe', new DispatchResult('log', 'ref-probe', DispatchState::Sent));

    return $url;
}

it('shows a sent campaign inside the site layout, between its header and footer', function (string $site): void {
    $html = (string) get(campaignArchiveSend($site, 'Bridge report'))->assertOk()->getContent();

    // The site's own chrome surrounds the frozen email, in document order
    $order = array_map(static fn (string $marker): int|false => strpos($html, $marker), [
        '<header',
        'id="genesis-content"',
        '<article class="aeb-archive">',
        'All decks report ready',
        '<footer',
    ]);
    $sorted = $order;
    sort($sorted);

    expect($order)->not->toContain(false)
        ->and($order)->toBe($sorted)
        ->and($html)->toMatch('#<h1[^>]*>Bridge report</h1>#');
})->with(['the root site' => ['kirk'], 'a site under a path' => ['spock']])->coversNothing();

it('puts the canonical link and OpenGraph tags in the head once, in place of the site SEO tags', function (string $site, string $name): void {
    $url = campaignArchiveSend($site, 'Bridge & <engine> report');
    $html = (string) get($url)->assertOk()->getContent();
    $head = substr($html, 0, (int) strpos($html, '</head>'));

    // Each tag is the archive page's own, and nothing in the head or body repeats it
    foreach ([
        '<link rel="canonical"' => '<link rel="canonical" href="'.$url.'/">',
        '<meta name="description"' => '<meta name="description" content="Status of the refit">',
        '<meta property="og:title"' => '<meta property="og:title" content="Bridge &amp; &lt;engine&gt; report">',
        '<meta property="og:url"' => '<meta property="og:url" content="'.$url.'/">',
        '<meta property="og:type"' => '<meta property="og:type" content="article">',
        '<meta property="og:site_name"' => '<meta property="og:site_name" content="'.$name.'">',
    ] as $tag => $expected) {
        expect($head)->toContain($expected)
            ->and(substr_count($html, $tag))->toBe(1);
    }

    // The subject is escaped once in the document title
    expect(preg_match('#<title>(.*?)</title>#s', $head, $title))->toBe(1)
        ->and(trim($title[1] ?? ''))->toBe('Bridge &amp; &lt;engine&gt; report');
})->with([
    'the root site' => ['kirk', 'Kirk Health'],
    'a site under a path' => ['spock', 'Spock &amp; Sons College'],
])->coversNothing();

it('keeps the site-wide noindex on an archive page', function (): void {
    $set = GlobalSet::make('campaign_archive_robots');
    if (! $set instanceof ConcreteGlobalSet) {
        throw new RuntimeException('GlobalSet::make() did not return a global set.');
    }

    $set->title('Robots');
    $set->sites(['kirk' => null]);
    $set->save();

    $variables = $set->makeLocalization('kirk');
    if (! $variables instanceof Variables) {
        throw new RuntimeException('makeLocalization() did not return variables.');
    }

    $variables->data(['discourage_indexing' => true]);
    $variables->save();

    $url = campaignArchiveSend('kirk', 'Bridge report');

    // Control: with the setting's global not named, the page has no robots tag
    config(['aether-seo.robots.meta_global' => null]);
    expect((string) get($url)->assertOk()->getContent())->not->toContain('<meta name="robots"');

    config(['aether-seo.robots.meta_global' => 'campaign_archive_robots']);
    expect((string) get($url)->assertOk()->getContent())->toContain('<meta name="robots" content="noindex, nofollow">');
})->coversNothing();

it('is on for this site, in the site layout', function (): void {
    expect(config('aether-email-builder.archive.enabled'))->toBeTrue()
        ->and(config('aether-email-builder.archive.layout'))->toBe('layout');
})->coversNothing();
