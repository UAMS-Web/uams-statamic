<?php

declare(strict_types=1);

use App\Services\LinkHealth\ContentItemType;
use App\Services\LinkHealth\LinkKind;
use App\Services\LinkHealth\LinkOccurrence;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\Report\LinkHealthReport;
use App\Services\LinkHealth\RunStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Statamic\Auth\User;
use Statamic\Facades\Site;
use Statamic\Sites\Site as StatamicSite;

/*
 | Do the Link Health pages render in the real Control Panel, and does a dismissal made on one
 | reach the other (#174)? Does focus land on the total when the pressed button is removed?
 | Do the page buttons load the next and the previous rows (#2658)?
 | Which rows are shown, and to whom, is covered by
 | `tests/Feature/CP/LinkHealth/LinkHealthUtilityTest.php`.
 |
 | @command vendor/bin/pest tests/Browser/CpLinkHealthSmokeTest.php
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->cpEmail = 'link-health-'.uniqid().'@example.test';
    $this->cpPassword = 'smoke-password-'.uniqid();
    $this->cpUser = seedCpSuperUser($this->cpEmail, $this->cpPassword);
});

afterEach(function (): void {
    /** @var User|null $user */
    $user = $this->cpUser;
    $user?->delete();
});

it('shows a stored link as text, dismisses it, and lists the dismissal', function (): void {
    /** @var string $cpEmail */
    $cpEmail = $this->cpEmail;
    /** @var string $cpPassword */
    $cpPassword = $this->cpPassword;

    $key = 'entry:pages:scotty:page_builder.2.cta.url';
    $value = 'https://example.com/<b>warp</b>';
    $site = mustBeString(mustBe(StatamicSite::class, Site::default(), 'the default site')->handle(), 'its handle');
    $store = app(RunStore::class);
    $run = $store->record(
        [$key => ProbeOutcome::Broken],
        [$key => $value],
        occurrences: [$key => new LinkOccurrence(
            ContentItemType::Entry,
            'pages',
            'scotty',
            $site,
            'page_builder',
            [2, 'cta', 'url'],
            $value,
            LinkKind::External,
            false,
        )],
    );
    $store->complete($run, [$key], []);

    $page = loginToCp($cpEmail, $cpPassword);

    // The markup in the stored address is shown, not rendered
    $page->navigate('/cp/utilities/link-health')
        ->assertSee($value)
        ->assertSee('page_builder.2.cta.url')
        ->assertSee('1 link');

    $page->click('[data-link-health-row] button')
        ->fill('[data-link-health-row] input[type="text"]', 'The archive is closed')
        ->press('Dismiss')
        ->assertSee('The archive is closed')
        ->assertScript('document.activeElement === document.querySelector("[data-link-health-total]")');
    assertNoAppJavaScriptErrors($page);

    $page->navigate('/cp/utilities/link-health/dismissals')
        ->assertSee($value)
        ->assertSee('The archive is closed')
        ->assertSee('1 dismissed link');

    $page->click('[data-link-health-dismissed] button')
        ->assertSee('No link is dismissed.')
        ->assertScript('document.activeElement === document.querySelector("[data-link-health-dismissed-total]")');
    assertNoAppJavaScriptErrors($page);
});

it('moves to the second page of stored links and back', function (): void {
    /** @var string $cpEmail */
    $cpEmail = $this->cpEmail;
    /** @var string $cpPassword */
    $cpPassword = $this->cpPassword;

    $site = mustBeString(mustBe(StatamicSite::class, Site::default(), 'the default site')->handle(), 'its handle');
    $values = [];
    $occurrences = [];

    // One link more than a page holds, listed in the order of their keys. The report lists a
    // link by the site it is on, so each one is stored with its place in the content.
    foreach (range(1, LinkHealthReport::PER_PAGE + 1) as $number) {
        $crew = sprintf('ensign-%02d', $number);
        $key = "entry:pages:{$crew}:page_builder.2.cta.url";
        $values[$key] = "https://example.com/{$crew}";
        $occurrences[$key] = new LinkOccurrence(
            ContentItemType::Entry,
            'pages',
            $crew,
            $site,
            'page_builder',
            [2, 'cta', 'url'],
            $values[$key],
            LinkKind::External,
            false,
        );
    }

    $first = 'https://example.com/ensign-01';
    $last = sprintf('https://example.com/ensign-%02d', LinkHealthReport::PER_PAGE + 1);
    $store = app(RunStore::class);
    $run = $store->record(array_map(fn (): ProbeOutcome => ProbeOutcome::Broken, $values), $values, occurrences: $occurrences);
    $store->complete($run, array_keys($values), []);

    $page = loginToCp($cpEmail, $cpPassword);

    $page->navigate('/cp/utilities/link-health')
        ->assertSee('Page 1 of 2')
        ->assertSee($first)
        ->assertDontSee($last);

    $page->press('Next page')
        ->assertSee('Page 2 of 2')
        ->assertSee($last)
        ->assertDontSee($first)
        ->assertCount('[data-link-health-row]', 1);

    $page->press('Previous page')
        ->assertSee('Page 1 of 2')
        ->assertSee($first)
        ->assertDontSee($last);
    assertNoAppJavaScriptErrors($page);
});
