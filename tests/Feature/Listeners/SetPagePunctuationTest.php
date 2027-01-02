<?php

declare(strict_types=1);

use App\Listeners\SetPagePunctuation;
use Illuminate\Http\Response;
use Statamic\Events\ResponseCreated;
use Tests\TestCase;

uses(TestCase::class);

covers(SetPagePunctuation::class);

/**
 * The page a visitor gets for some HTML, after every listener of the page event has run.
 *
 * @param  string  $html  The rendered page
 * @param  array<string, string>  $headers  The response's headers
 * @return string The page that is sent, and stored in the page cache
 */
function pageAfterListeners(string $html, array $headers = []): string
{
    $response = new Response($html, 200, $headers);

    ResponseCreated::dispatch($response, null);

    return (string) $response->getContent();
}

it('sets the punctuation where WordPress does', function (string $html): void {
    expect(pageAfterListeners(sprintf($html, "Women's")))->toBe(sprintf($html, 'Women’s'));
})->with([
    'a breadcrumb' => '<ol class="breadcrumb"><li class="breadcrumb-item"><a href="/"><span>%s</span></a></li></ol>',
    'the title of a post' => '<header class="entry-header"><hgroup class="entry-title"><h1>%s</h1></hgroup></header>',
    'the title of a page' => '<div class="graphic-title-heading"><h1 class="entry-title">%s</h1></div>',
    'a menu item' => '<li class="nav-item"><a class="nav-link">%s</a></li>',
    'a menu item on a phone' => '<li><a class="mobile-nav-link">%s</a></li>',
    'the body of a post' => '<div class="entry-content clearfix"><p>%s</p></div>',
    'a content block' => '<div class="entry-content"><section class="uams-module content-block"><div class="module-body"><ul><li>%s</li></ul></div></section></div>',
    'a call to action' => '<section class="uams-module cta-bar"><div class="cta-body"><p>%s</p></div></section>',
    'a call-out' => '<section class="uams-module call-out"><div class="call-out-body"><p>%s</p></div></section>',
    'the text of a list item' => '<section class="uams-module"><div class="item-body"><p class="item-text">%s</p></div></section>',
    'the introduction of a provider list' => '<section class="uams-module provider-list"><div class="module-description"><p>%s</p></div></section>',
    'the title of a card' => '<div class="card"><h2 class="card-title h5">%s</h2></div>',
    'the title of an area of expertise card' => '<article class="card expertise-card"><h3 class="card-title h5"><a>%s</a></h3></article>',
    'the excerpt of a post card' => '<div class="card"><div class="card-text"><p>%s</p></div></div>',
    'the title of a linked page' => '<section class="uams-module link-list"><h3 class="h5"><a class="stretched-link">%s</a></h3></section>',
    'the location of a provider' => '<div class="card provider-card"><li><span class="location-name">%s</span></li></div>',
    'a row of a location table' => '<section class="uams-module"><table class="table location-table"><tbody><tr><th><a>%s</a></th></tr></tbody></table></section>',
    'the heading of the areas within an area' => '<section class="uams-module aoe-areas-within"><h2 class="module-title"><span>%s</span></h2></section>',
    'the heading of a related resource' => '<section class="uams-module stacked-image-text" id="related-resources"><div class="card"><h3 class="card-title h5">%s</h3></div></section>',
    'a related resource in a list' => '<section class="uams-module link-list" id="related-resources"><h3 class="h5"><a>%s</a></h3></section>',
    'a location card' => '<section class="uams-module location-list"><div class="card"><h3 class="card-title h5"><a>%s</a></h3></div></section>',
    'a location of a provider' => '<section class="uams-module profile-locations" id="locations"><div class="card"><h3 class="card-title h5"><a>%s</a></h3></div></section>',
    'a related area of expertise' => '<section class="uams-module link-list" id="related-expertise"><h3 class="h5"><a>%s</a></h3></section>',
    'a related news story' => '<section class="uams-module link-list" id="related-news"><h3 class="h5"><a>%s</a></h3></section>',
    'the line below the related resources' => '<section class="uams-module" id="related-resources"><div class="more"><p class="lead">%s</p></div></section>',
]);

it('leaves the quotes of a text field as WordPress does', function (string $html): void {
    $page = "<div class=\"entry-content\">{$html}</div>";

    expect(pageAfterListeners($page))->toBe($page);
})->with([
    'the heading of a block' => "<section class=\"uams-module content-block\"><h2 class=\"module-title\"><span class=\"title\">It's</span></h2></section>",
    'the heading of a call to action' => "<section class=\"uams-module cta-bar\"><div class=\"cta-heading\"><h2>It's</h2></div></section>",
    'a button' => "<section class=\"uams-module cta-bar\"><div class=\"cta-body\"><div class=\"btn-container\"><a class=\"btn\">It's</a></div></div></section>",
    'text beside an image' => "<section class=\"uams-module side-by-side\"><div class=\"text-inner-container\"><p>It's</p></div></section>",
    'the summary of a linked page' => "<section class=\"uams-module link-list\"><div class=\"text-container\"><p>It's</p></div></section>",
    'the name of a provider' => '<div class="card provider-card"><h3 class="card-title h6"><span class="name">Example "Ex" Person</span></h3></div>',
    'the summary of a card' => "<div class=\"card\"><p class=\"card-text\">It's</p></div>",
    'the title of a stacked card' => "<section class=\"uams-module stacked-image-text\"><div class=\"card\"><h3 class=\"card-title h5\">It's</h3></div></section>",
    'the summary of a related area of expertise' => "<section class=\"uams-module link-list\" id=\"related-expertise\"><p>It's</p></section>",
    'a related condition' => "<section class=\"uams-module\" id=\"conditions\"><a class=\"btn btn-outline-primary\">It's</a></section>",
]);

it('reads a page with its character set named', function (): void {
    expect(pageAfterListeners("<hgroup class=\"entry-title\">It's</hgroup>", ['Content-Type' => 'text/html; charset=UTF-8']))
        ->toBe('<hgroup class="entry-title">It’s</hgroup>');
});

it('leaves a response that is not a page', function (string $type): void {
    $feed = "<hgroup class=\"entry-title\">It's</hgroup>";

    expect(pageAfterListeners($feed, ['Content-Type' => $type]))->toBe($feed);
})->with(['application/json', 'application/rss+xml', 'text/plain']);

it('leaves a page whose text cannot be read', function (): void {
    $response = new class('', 200, ['Content-Type' => 'text/html']) extends Response
    {
        public int $written = 0;

        #[Override]
        public function getContent(): string|false
        {
            return false;
        }

        #[Override]
        public function setContent(mixed $content): static
        {
            $this->written++;

            return parent::setContent($content);
        }
    };

    $before = $response->written;

    new SetPagePunctuation()->handle(new ResponseCreated($response, null));

    expect($response->written)->toBe($before);
});

it('leaves an empty response empty', function (): void {
    expect(pageAfterListeners(''))->toBe('');
});
