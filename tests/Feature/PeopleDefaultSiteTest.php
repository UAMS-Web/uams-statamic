<?php

declare(strict_types=1);

use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry;
use Statamic\Entries\EntryCollection as EntryResults;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Query\StatusQueryBuilder;
use Statamic\Stache\Query\EntryQueryBuilder;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

/**
 * The `people` collection is limited to the `default` site until its content is
 * localized (UAMS-Web/uams-statamic#2211), and an entry on another site can still
 * name a person, because the field looks across sites.
 *
 * @command  php artisan test --compact tests/Feature/PeopleDefaultSiteTest.php
 */
uses(TestCase::class);

afterEach(function (): void {
    Site::setCurrent('default');
});

/**
 * The site's own `people` collection.
 */
function defaultSitePeople(): EntryCollection
{
    ContentSubmodule::requireCollection(Collection::find('people'), 'people');

    return mustBe(EntryCollection::class, Collection::find('people'), 'the people collection');
}

/**
 * The site each stored person is on, keyed by the person's id.
 *
 * @return array<string, string>
 */
function peopleSitesById(): array
{
    $sites = [];

    /** @var iterable<int, mixed> $entries */
    $entries = mustBe(EntryQueryBuilder::class, defaultSitePeople()->queryEntries(), 'the people query')->get();

    foreach ($entries as $entry) {
        $person = mustBe(Entry::class, $entry, 'a person');
        $sites[mustBeString($person->id(), 'a person id')] = mustBeString($person->locale(), 'a person site');
    }

    return $sites;
}

/**
 * The provider picker of a clinical resource, which is an entry on `health`.
 */
function healthProviderPicker(): Field
{
    $resources = mustBe(EntryCollection::class, Collection::find('clinical_resources'), 'clinical_resources');
    $blueprint = mustBe(Blueprint::class, $resources->entryBlueprint('provider_spotlight'), 'the provider spotlight blueprint');

    return mustBe(Field::class, $blueprint->field('clinical_providers'), 'the provider picker');
}

it('lists people on the default site only, where every person is', function (): void {
    expect(mustBe(Illuminate\Support\Collection::class, defaultSitePeople()->sites(), 'the sites')->all())->toBe(['default'])
        ->and(array_values(array_unique(peopleSitesById())))->toBe(['default']);
})->coversNothing();

it('offers people on an entry of another site only where the field looks across sites', function (bool $acrossSites): void {
    $people = peopleSitesById();

    // The picker's eligibility scope needs a published location, which the committed content
    // does not hold. It is left out, because this case is about the site and not eligibility.
    $config = healthProviderPicker()->config();
    expect($config['select_across_sites'] ?? null)->toBeTrue();
    unset($config['query_scopes']);
    $config['select_across_sites'] = $acrossSites;

    $user = mustBe(FileUser::class, User::make(), 'a super user');
    $user->email('james.kirk@example.com');
    $user->makeSuper();
    actingAs($user);

    $response = getJson(mustBeString(cp_route('relationship.index'), 'the relationship index route').'?'.http_build_query([
        'config' => base64_encode((string) json_encode($config)),
        'site' => 'health',
        'perPage' => count($people),
    ]));

    $response->assertOk();
    $offered = array_column(mustBeArray($response->json('data'), 'the offered people'), 'id');

    expect($offered)->toEqualCanonicalizing($acrossSites ? array_keys($people) : []);
})->with([
    'across sites, as the provider picker does' => [true],
    'on its own site alone' => [false],
])->coversNothing();

it('resolves a selected person on an entry of another site', function (): void {
    $id = array_key_first(peopleSitesById());

    Site::setCurrent('health');
    $field = mustBe(Field::class, healthProviderPicker()->newInstance(), 'the field');
    $augmented = mustBe(Field::class, mustBe(Field::class, $field->setValue([$id]), 'the field')->augment(), 'the augmented field');
    $value = mustBe(Value::class, $augmented->value(), 'the augmented value');
    $selected = mustBe(StatusQueryBuilder::class, $value->value(), 'the selected people');

    $found = mustBe(EntryResults::class, $selected->get(), 'the selected people')->all();

    expect($found)->toHaveCount(1)
        ->and(mustBe(Entry::class, $found[0], 'the selected person')->id())->toBe($id);
})->coversNothing();
