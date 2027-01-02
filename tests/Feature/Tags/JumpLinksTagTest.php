<?php

declare(strict_types=1);

use App\Tags\JumpLinks;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Antlers;
use Statamic\Facades\Cascade;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\GlobalSet as GlobalSetItem;
use Statamic\Globals\Variables;
use Tests\TestCase;

uses(TestCase::class);

covers(JumpLinks::class);

/**
 * Coverage for the jump-links nav (UAMS-Web/uams-statamic#1575): the
 * `jump_links` tag ({@see JumpLinks}), its `partials/jump_links` markup, and the
 * three Find-a-Doc profile views that use it.
 *
 * The tag is driven through Antlers with literal sections, so each case states the
 * headings it renders. The view cases render real section partials inside the tag where
 * they render hermetically, and otherwise read the templates for the wiring.
 *
 * @command  php artisan test --compact tests/Feature/Tags/JumpLinksTagTest.php
 */

/**
 * Render content inside the tag.
 *
 * @param  array<array-key, mixed>  $scope  The scope the content renders in.
 */
function renderJumpLinks(string $content, string $params = '', array $scope = []): string
{
    return (string) Antlers::parse('{{ jump_links'.$params.' }}'.$content.'{{ /jump_links }}', $scope);
}

/**
 * The links the nav renders, as id to label.
 *
 * @return array<string, string>
 */
function jumpLinkTargets(string $html): array
{
    preg_match('~<nav [^>]*id="jump-links".*?</nav>~s', $html, $nav);
    preg_match_all('~<a class="nav-link" href="#([^"]+)">([^<]*)</a>~', $nav[0] ?? '', $links, PREG_SET_ORDER);

    $targets = [];
    foreach ($links as $link) {
        $targets[$link[1]] = html_entity_decode($link[2]);
    }

    return $targets;
}

/**
 * The ids listed under each item of the nav.
 *
 * @return array<string, list<string>>
 */
function jumpLinkSubmenus(string $html): array
{
    preg_match_all('~<li class="nav-item(?: dropdown)?"><a class="nav-link" href="#([^"]+)">[^<]*</a>(<ul class="dropdown-menu">.*?</ul>)?</li>~s', $html, $items, PREG_SET_ORDER);

    $submenus = [];
    foreach ($items as $item) {
        preg_match_all('~href="#([^"]+)"~', $item[2] ?? '', $links);
        $submenus[$item[1]] = $links[1];
    }

    return $submenus;
}

/**
 * The nav the shared partial renders for the given links, as the tag places it.
 *
 * @param  list<array{id: string, label: string}>  $links  The links, in page order.
 */
function expectedJumpLinksNav(array $links): string
{
    return (string) Antlers::parse('{{ partial:jump_links :links="links" }}', ['links' => $links]);
}

it('shows the nav, named by its Contents heading, once two sections render', function (): void {
    $html = renderJumpLinks('<h2 id="hours" data-jump-link="">Hours</h2><p>x</p><h2 id="parking" data-jump-link="Parking Information">Parking and Directions</h2>');

    expect($html)->toContain('<nav class="uams-module less-padding navbar navbar-dark navbar-expand-xs jump-links" id="jump-links" aria-labelledby="jump-links-title">')
        ->and($html)->toContain('<h2 id="jump-links-title">Contents</h2>')
        ->and(jumpLinkTargets($html))->toBe(['hours' => 'Hours', 'parking' => 'Parking Information']);
});

it('takes the heading from the Find-a-Doc settings, escaped, and falls back when it is empty', function (?string $title, string $heading): void {
    $html = renderJumpLinks(
        '<h2 id="hours" data-jump-link="">Hours</h2>',
        ' min="1"',
        ['uams_fad_settings' => ['fad_jump_links_title' => $title]]
    );

    // The heading keeps the id that names the nav
    expect($html)->toContain('aria-labelledby="jump-links-title"')
        ->and($html)->toContain('<h2 id="jump-links-title">'.$heading.'</h2>');
})->with([
    'a title' => ['Ship Directory', 'Ship Directory'],
    'markup in a title' => ['Sickbay <b>&</b> Bridge', 'Sickbay &lt;b&gt;&amp;&lt;/b&gt; Bridge'],
    'an empty title' => ['', 'Contents'],
    'no title' => [null, 'Contents'],
]);

it('reads the heading from the settings global as a page holds it', function (): void {
    $set = mustBe(GlobalSetItem::class, GlobalSet::make('uams_fad_settings'), 'a global set');
    $variables = mustBe(Variables::class, $set->makeLocalization('default'), 'its values');
    $variables->data(['fad_jump_links_title' => 'Ship Directory']);

    expect(renderJumpLinks('<h2 id="hours" data-jump-link="">Hours</h2>', ' min="1"', ['uams_fad_settings' => $variables]))
        ->toContain('<h2 id="jump-links-title">Ship Directory</h2>');
});

it('prints the elements and classes Find-a-Doc styles, with a button that opens the links', function (): void {
    $html = expectedJumpLinksNav([['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']]);

    expect(preg_replace('~>\s+<~', '><', $html))
        ->toContain('<button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#jump-link-nav" aria-controls="jump-link-nav" aria-expanded="false" aria-label="Toggle navigation"><span class="navbar-toggler-icon"></span></button>')
        ->toContain('<div class="collapse navbar-collapse inner-container" id="jump-link-nav"><ul class="nav navbar-nav"><li class="nav-item"><a class="nav-link" href="#a">A</a></li><li class="nav-item"><a class="nav-link" href="#b">B</a></li></ul></div></nav>');
});

it('shows no nav with fewer than two sections', function (string $content): void {
    $html = renderJumpLinks('<!--jump-links-->'.$content);

    expect($html)->not->toContain('<nav')
        ->and($html)->not->toContain('<!--jump-links-->')
        ->and($html)->toContain($content);
})->with([
    'none' => ['<p>Nothing to list.</p>'],
    'one' => ['<h2 id="hours" data-jump-link="">Hours</h2>'],
    'one marked, one unmarked' => ['<h2 data-jump-link="">Hours</h2><h2>Address</h2>'],
]);

it('honors a different threshold', function (): void {
    $one = '<h2 id="hours" data-jump-link="">Hours</h2>';

    expect(renderJumpLinks($one, ' min="1"'))->toContain('<nav')
        ->and(renderJumpLinks($one.'<h2 data-jump-link="">B</h2>', ' min="3"'))->not->toContain('<nav');
});

it('gives a heading without an id a unique one that its link reaches', function (): void {
    // One duplicate first: a mutant that drops the number from the id fails this render
    // instead of looping forever on the render below, where its numberless id is taken too.
    expect(jumpLinkTargets(renderJumpLinks('<h2 id="jump-hours">Elsewhere</h2><h2 data-jump-link="">Hours</h2>', ' min="1"')))
        ->toBe(['jump-hours-2' => 'Hours']);

    $html = renderJumpLinks('<h2 id="jump-telemedicine">Elsewhere</h2><h2 data-jump-link="">Telemedicine</h2><h2 data-jump-link="Telemedicine">Virtual Visits</h2>');

    expect(jumpLinkTargets($html))->toBe(['jump-telemedicine-2' => 'Telemedicine', 'jump-telemedicine-3' => 'Telemedicine'])
        ->and($html)->toContain('<h2 data-jump-link="" id="jump-telemedicine-2">Telemedicine</h2>')
        ->and($html)->toContain('<h2 data-jump-link="Telemedicine" id="jump-telemedicine-3">Virtual Visits</h2>');

    // Every id in the page is unique.
    preg_match_all('~\sid="([^"]+)"~', $html, $ids);
    expect($ids[1])->toBe(array_values(array_unique($ids[1])));
});

it('takes an empty label from the heading text, and escapes labels', function (): void {
    $html = renderJumpLinks('<h2 id="a" data-jump-link=""><span class="title">Areas Within <b>Heart</b></span></h2><h2 id="b" data-jump-link="Treatments &amp; Procedures">T</h2>');

    expect(jumpLinkTargets($html))->toBe(['a' => 'Areas Within Heart', 'b' => 'Treatments & Procedures'])
        ->and($html)->toContain('<a class="nav-link" href="#b">Treatments &amp; Procedures</a>');
});

it('places the nav at the marker, or before the content without one', function (): void {
    $sections = '<h2 id="a" data-jump-link="">A</h2><h2 id="b" data-jump-link="">B</h2>';

    $marked = renderJumpLinks('<p>Lead</p><!--jump-links-->'.$sections);
    expect(strpos($marked, '<p>Lead</p>'))->toBeLessThan((int) strpos($marked, '<nav'))
        ->and(strpos($marked, '<nav'))->toBeLessThan((int) strpos($marked, '<h2 id="a"'))
        ->and($marked)->not->toContain('<!--jump-links-->');

    $unmarked = renderJumpLinks('<p>Lead</p>'.$sections);
    expect(strpos($unmarked, '<nav'))->toBeLessThan((int) strpos($unmarked, '<p>Lead</p>'));
});

it('returns the sections exactly as they rendered, with every marker dropped, below the threshold', function (): void {
    $html = renderJumpLinks('<p>Lead</p><!--jump-links--><h2 id="hours" data-jump-link="">Hours</h2><!--jump-links--><p>End</p>');

    expect($html)->toBe('<p>Lead</p><h2 id="hours" data-jump-link="">Hours</h2><p>End</p>');
});

it('puts the nav in place of the first marker and drops the rest, leaving the content otherwise intact', function (): void {
    $html = renderJumpLinks('<p>Lead</p><!--jump-links--><h2 id="a" data-jump-link="">A</h2><!--jump-links--><h2 id="b" data-jump-link="">B</h2>');

    expect($html)->toBe(
        '<p>Lead</p>'
        .expectedJumpLinksNav([['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']])
        .'<h2 id="a" data-jump-link="">A</h2><h2 id="b" data-jump-link="">B</h2>'
    );
});

it('trims the link text and decodes its entities, quotes included, before deriving an id', function (string $heading): void {
    $html = renderJumpLinks($heading, ' min="1"');

    expect(jumpLinkTargets($html))->toBe(['jump-women-s-children-s' => 'Women\'s & Children"s']);
})->with([
    'from the attribute' => ['<h2 data-jump-link=" Women&#039;s &amp; Children&quot;s ">Elsewhere</h2>'],
    'from the heading text' => ["<h2 data-jump-link=\"\">\n  Women&#039;s <b>&amp;</b>\n Children&quot;s </h2>"],
]);

it('leaves a marked heading with no text untouched and out of the nav', function (): void {
    $empty = '<h2 data-jump-link=""> <b></b> </h2>';
    $named = '<h2 id="a" data-jump-link="">A</h2>';

    expect(renderJumpLinks($empty.$named, ' min="1"'))->toBe(expectedJumpLinksNav([['id' => 'a', 'label' => 'A']]).$empty.$named)
        ->and(renderJumpLinks($empty.$named))->toBe($empty.$named);
});

it('derives an id with no stray dashes, or a fallback when the label has no letters or digits', function (): void {
    $html = renderJumpLinks('<h2 data-jump-link="Hours!">Hours</h2><h2 data-jump-link="!!!">Symbols</h2>');

    expect(jumpLinkTargets($html))->toBe(['jump-hours' => 'Hours!', 'jump-section' => '!!!']);
});

it('lists a related-entities group only when the caller names a link', function (): void {
    $entries = [['title' => 'Heart Failure', 'url' => '/conditions/heart-failure']];
    $html = renderJumpLinks(
        '{{ partial:clinical_resources/related_list :entries="conditions" heading="Conditions" jump_link="Conditions" }}'
        .'{{ partial:clinical_resources/related_list :entries="treatments" heading="Treatments" jump_link="Treatments & Procedures" }}'
        .'{{ partial:clinical_resources/related_list :entries="conditions" heading="Unlisted" }}',
        '',
        ['conditions' => $entries, 'treatments' => $entries]
    );

    expect(array_values(jumpLinkTargets($html)))->toBe(['Conditions', 'Treatments & Procedures'])
        ->and($html)->toContain('<h2 class="h5">Unlisted</h2>');
});

it('wraps each profile view section list in the tag', function (string $view, string $first): void {
    $source = File::get(servedResourcePath('views/'.$view.'/show.antlers.html'));
    $open = strpos($source, '{{ jump_links }}');
    $close = strpos($source, '{{ /jump_links }}');

    expect($open)->toBeInt()
        ->and($close)->toBeInt()
        ->and($open < (int) strpos($source, $first) && strpos($source, $first) < $close)->toBeTrue();
})->with([
    'locations' => ['clinical_locations', '{{ partial:clinical_locations/profile_details }}'],
    'expertise' => ['clinical_expertise', '{{ partial:clinical_expertise/related }}'],
    'resources' => ['clinical_resources', '{{ partial:clinical_resources/related }}'],
]);

it('marks the sections Find-a-Doc links to on each profile', function (string $file, int $marked): void {
    $source = File::get(servedResourcePath('views/'.$file));

    expect(substr_count($source, 'data-jump-link=').substr_count($source, 'jump_link="'))->not->toBe('00')
        ->and(substr_count($source, 'data-jump-link=') + substr_count($source, ' jump_link="'))->toBe($marked);
})->with([
    'location details: alert, closing, opening, parking (two forms), appointment (two forms), telemedicine' => ['clinical_locations/_profile_details.antlers.html', 8],
    'location About and Schedule' => ['clinical_locations/_profile_overview.antlers.html', 2],
    'location child clinics' => ['clinical_locations/_child_locations.antlers.html', 1],
    'location providers' => ['clinical_locations/_providers.antlers.html', 1],
    'location related lists' => ['clinical_locations/show.antlers.html', 6],
    'expertise Areas Within' => ['clinical_expertise/_areas_within.antlers.html', 1],
    'expertise related blocks' => ['clinical_expertise/_related.antlers.html', 7],
    'expertise appointment' => ['clinical_expertise/_appointment.antlers.html', 1],
    'resource related blocks' => ['clinical_resources/_related.antlers.html', 7],
    'resource appointment' => ['clinical_resources/_appointment.antlers.html', 1],
]);

it('links a location profile to the sections it renders, and to no others', function (): void {
    $location = [
        'title' => 'Enterprise Clinic',
        'about' => '<p>A full-service clinic.</p>',
        'resolved_parking_instructions' => 'Use Garage B.',
        'telemed_query' => true,
    ];
    $html = renderJumpLinks(
        '{{ partial:clinical_locations/profile_details }}',
        '',
        $location
    );
    $targets = jumpLinkTargets($html);

    expect(array_values($targets))->toBe(['About', 'Parking Information', 'Telemedicine']);

    // Each link reaches a heading carrying that id, and the parking button's section keeps its own.
    foreach (array_keys($targets) as $id) {
        expect(preg_match('~<h2[^>]*\sid="'.preg_quote($id, '~').'"~', $html))->toBe(1);
    }
    expect($html)->toContain('<section class="uams-module bg-auto" id="parking-info">');

    // A location rendering only one of them shows no nav.
    $alone = renderJumpLinks('{{ partial:clinical_locations/profile_details }}', '', ['title' => 'Enterprise Clinic', 'telemed_query' => true]);
    expect($alone)->not->toContain('<nav');
});

it('lists a marked subheading under the item it names, and leaves out one naming no item', function (): void {
    $html = renderJumpLinks(
        '<h2 id="description" data-jump-link="About">About the Clinic</h2>'
        .'<h3 id="affiliation" data-jump-link-under="About">Affiliation</h3>'
        .'<h3 data-jump-link-under="About">Prescription <em>Information</em></h3>'
        .'<h3 id="lost" data-jump-link-under="Parking">Lost</h3>'
        .'<h2 id="hours" data-jump-link="">Hours</h2>'
    );

    expect(preg_replace('~>\s+<~', '><', $html))
        ->toContain('<li class="nav-item dropdown"><a class="nav-link" href="#description">About</a><ul class="dropdown-menu"><li class="nav-item"><a class="nav-link" href="#affiliation">Affiliation</a></li><li class="nav-item"><a class="nav-link" href="#jump-prescription-information">Prescription Information</a></li></ul></li>')
        ->toContain('<li class="nav-item"><a class="nav-link" href="#hours">Hours</a></li>')
        ->toContain('<h3 data-jump-link-under="About" id="jump-prescription-information">Prescription <em>Information</em></h3>')
        ->and(jumpLinkTargets($html))->not->toHaveKey('lost');
});

it('finds the item a subheading names when the name holds entities or surrounding space', function (): void {
    $html = renderJumpLinks(
        '<h2 id="care" data-jump-link="Women&#039;s &amp; &quot;Children&quot;">Care</h2>'
        .'<h3 id="clinics" data-jump-link-under=" Women&#039;s &amp; &quot;Children&quot; ">Clinics</h3>'
        .'<h2 id="hours" data-jump-link="">Hours</h2>'
    );

    expect(jumpLinkSubmenus($html))->toBe(['care' => ['clinics'], 'hours' => []]);
});

it('lists a subheading once, under the first of two items with the name it gives', function (): void {
    $html = renderJumpLinks(
        '<h2 id="first" data-jump-link="About">A</h2>'
        .'<h2 id="second" data-jump-link="About">B</h2>'
        .'<h3 id="sub" data-jump-link-under="About">Sub</h3>'
    );

    expect(jumpLinkSubmenus($html))->toBe(['first' => ['sub'], 'second' => []]);
});

it('shows no submenu for an item without subheadings when the page has a `children` value', function (): void {
    Cascade::set('children', [['id' => 'page-child', 'label' => 'Page child']]);

    $html = renderJumpLinks('<h2 id="a" data-jump-link="">A</h2><h2 id="b" data-jump-link="">B</h2>');

    expect(jumpLinkSubmenus($html))->toBe(['a' => [], 'b' => []]);
});

it('does not count a subheading toward the threshold', function (): void {
    $html = renderJumpLinks('<h2 id="a" data-jump-link="About">About</h2><h3 id="b" data-jump-link-under="About">B</h3>');

    expect($html)->not->toContain('<nav');
});
