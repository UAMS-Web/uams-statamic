<?php

declare(strict_types=1);

use App\Services\EmailBuilder\Content\PeopleSource;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Tests\Support\Doubles\EmailPeopleMedicalGate;
use Tests\Support\EmailCampaignFixtures as Campaigns;
use Tests\Support\StacheIsolatedTestCase;

/**
 * A campaign lists people at the profile its own site shows (#2429).
 *
 * @command php artisan test --compact tests/Feature/EmailBuilder/PeopleSourceTest.php
 */
uses(StacheIsolatedTestCase::class);
covers(PeopleSource::class);

beforeEach(function (): void {
    Campaigns::sites();
    Campaigns::collection('people', ['default'], '/people/{slug}');
    config(['people_lenses.lenses' => [
        'medical' => ['template' => 'people/show', 'gate' => EmailPeopleMedicalGate::class, 'route' => 'medical/{slug}', 'sites' => ['spock', 'sulu']],
        'crew' => ['template' => 'people/show', 'gate' => null, 'route' => 'crew/{slug}', 'sites' => ['news']],
    ]]);
});

it('links a person to their own page on the site that holds them', function (): void {
    $id = Campaigns::entry('people', 'default', 'james-kirk', ['title' => 'James T. Kirk']);

    $selection = Campaigns::select('email_people', 'default', ['picks' => [$id]]);

    expect($selection->items)->toHaveCount(1)
        ->and($selection->items[0]->title)->toBe('James T. Kirk')
        ->and($selection->items[0]->url)->toBe('http://localhost/people/james-kirk')
        ->and($selection->missing)->toBe(0);
});

it('links a person to the lens that admits them on another site, and leaves out one no lens admits', function (): void {
    $mccoy = Campaigns::entry('people', 'default', 'leonard-mccoy');
    $scott = Campaigns::entry('people', 'default', 'montgomery-scott');

    $spock = Campaigns::select('email_people', 'spock', ['picks' => [$scott, $mccoy]]);

    expect(array_column($spock->items, 'url'))->toBe(['http://localhost/spock/medical/leonard-mccoy'])
        ->and(array_keys($spock->items))->toBe([0])
        ->and($spock->missing)->toBe(1)
        // A lens with no gate admits everyone
        ->and(Campaigns::urls('email_people', 'news', ['picks' => [$scott, $mccoy]]))
        ->toBe(['http://localhost/news/crew/montgomery-scott', 'http://localhost/news/crew/leonard-mccoy'])
        // The gate is asked about the sending site
        ->and(Campaigns::select('email_people', 'sulu', ['picks' => [$mccoy]])->missing)->toBe(1);
});

it('goes on to the next lens when the first refuses a person', function (): void {
    config(['people_lenses.lenses.crew.sites' => ['news', 'spock'], 'people_lenses.lenses.crew.route' => '/crew/{slug}']);
    $scott = Campaigns::entry('people', 'default', 'montgomery-scott');
    $mccoy = Campaigns::entry('people', 'default', 'leonard-mccoy');

    expect(Campaigns::urls('email_people', 'spock', ['picks' => [$scott, $mccoy]]))
        ->toBe(['http://localhost/spock/crew/montgomery-scott', 'http://localhost/spock/medical/leonard-mccoy']);
});

it('leaves out a person with no slug where a lens would show them', function (): void {
    $id = Campaigns::entry('people', 'default', 'scotty');
    $person = mustBe(Entry::class, EntryFacade::find($id), 'the person');
    $person->slug(null);
    $person->saveQuietly();

    expect(Campaigns::select('email_people', 'news', ['picks' => [$id]])->missing)->toBe(1);
});

it('leaves out a person whose profile visitors cannot open, on their own site and through a lens', function (array $data): void {
    /** @var array<string, mixed> $data */
    $id = Campaigns::entry('people', 'default', 'leonard-mccoy', $data);

    foreach (['default', 'spock', 'news'] as $site) {
        $selection = Campaigns::select('email_people', $site, ['picks' => [$id]]);
        expect($selection->items)->toBe([])
            ->and($selection->missing)->toBe(1);
    }
})->with([
    'draft' => [['published' => false]],
    'Editors Only' => [['editors_only' => true]],
    'password protected' => [['password_protected' => true]],
    'protected by a scheme' => [['protect' => 'logged_in']],
    'untitled' => [['title' => '']],
]);

it('leaves out a pick that is not a person, or is gone', function (): void {
    Campaigns::collection('posts', ['default'], '/posts/{slug}');
    $post = Campaigns::entry('posts', 'default', 'log');

    expect(Campaigns::select('email_people', 'default', ['picks' => [$post, 'gone']])->missing)->toBe(2);
});

it('lists nobody until someone is picked', function (): void {
    Campaigns::entry('people', 'default', 'james-kirk');

    $selection = Campaigns::select('email_people', 'default');

    expect($selection->items)->toBe([])->and($selection->missing)->toBe(0);
});

it('compiles a campaign with the open person and without the protected one, though both are picked', function (): void {
    $hidden = Campaigns::entry('people', 'default', 'gary-seven', ['editors_only' => true]);
    $open = Campaigns::entry('people', 'default', 'leonard-mccoy');

    expect(Campaigns::compile('email_people', 'spock', ['picks' => [$hidden, $open]]))
        ->toContain('http://localhost/spock/medical/leonard-mccoy')
        ->toContain('Leonard Mccoy')
        ->not->toContain('gary-seven')
        ->not->toContain('Gary Seven');
});

it('offers picks from the site that holds the people', function (): void {
    $fields = array_column(Campaigns::source('email_people')->fields(), 'field', 'handle');

    expect(array_keys($fields))->toBe(['picks'])
        ->and($fields['picks'])->toHaveKeys(['display', 'instructions'])
        ->and($fields['picks'])->toMatchArray(['type' => 'entries', 'collections' => ['people'], 'max_items' => 10, 'create' => false, 'select_across_sites' => true]);
});
