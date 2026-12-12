<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\GlobalSet;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Value;
use Statamic\Globals\GlobalSet as GlobalSetModel;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaBlueprintDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaSectionDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * `SchemaTemplatesCascadeService::resolve()` over stub defaults repositories: the
 * entity shapes it reads (entry, term, neither), the tri-state `enabled` cascade,
 * the single-entry-id normalization, and the multisite global overrides when the
 * global set or its localization is missing. The webpage/main-content precedence
 * itself is pinned in tests/Unit/Services/SchemaTemplates/SchemaTemplatesCascadePrecedenceTest.php.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaTemplatesCascadeServiceTest.php
 */

/**
 * A service over repositories that answer with the given site, section and
 * blueprint defaults, expecting the handles an entity resolves to.
 *
 * @param  array<array-key, mixed>  $site
 * @param  array<array-key, mixed>  $section
 * @param  array<array-key, mixed>  $blueprint
 */
function cascadeServiceWith(array $site, array $section = [], array $blueprint = [], string $siteHandle = 'default', string $type = 'collection'): SchemaTemplatesCascadeService
{
    $siteRepo = Mockery::mock(SchemaSiteDefaultsRepository::class);
    $siteRepo->shouldReceive('get')->with($siteHandle)->andReturn($site);
    $sectionRepo = Mockery::mock(SchemaSectionDefaultsRepository::class);
    $sectionRepo->shouldReceive('get')->with('pages', $type)->andReturn($section);
    $blueprintRepo = Mockery::mock(SchemaBlueprintDefaultsRepository::class);
    $blueprintRepo->shouldReceive('get')->with('pages', 'page', $type)->andReturn($blueprint);

    return new SchemaTemplatesCascadeService($siteRepo, $sectionRepo, $blueprintRepo);
}

/**
 * A service whose repositories must never be read, for entities that stop early.
 */
function cascadeServiceUnread(): SchemaTemplatesCascadeService
{
    $siteRepo = Mockery::mock(SchemaSiteDefaultsRepository::class);
    $siteRepo->shouldNotReceive('get');
    $sectionRepo = Mockery::mock(SchemaSectionDefaultsRepository::class);
    $sectionRepo->shouldNotReceive('get');
    $blueprintRepo = Mockery::mock(SchemaBlueprintDefaultsRepository::class);
    $blueprintRepo->shouldNotReceive('get');

    return new SchemaTemplatesCascadeService($siteRepo, $sectionRepo, $blueprintRepo);
}

/**
 * An entry in the `pages` collection on the given site, with the given blueprint
 * handle (or none) and `schema_templates` value.
 */
function cascadeEntry(mixed $schemaTemplates, ?string $blueprintHandle = 'page', mixed $locale = 'default'): EntryModel
{
    $collection = Mockery::mock(Collection::class);
    $collection->shouldReceive('handle')->andReturn('pages');

    $blueprint = null;
    if ($blueprintHandle !== null) {
        $blueprint = Mockery::mock(Blueprint::class);
        $blueprint->shouldReceive('handle')->andReturn($blueprintHandle);
    }

    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('locale')->andReturn($locale);
    $entry->shouldReceive('collection')->andReturn($collection);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('get')->with('schema_templates')->andReturn($schemaTemplates);
    $entry->shouldReceive('get')->with('schema_medicalorganization_subtype')->andReturnNull();

    return $entry;
}

/**
 * Stub the multisite global set lookup: no set at all, or a set with no
 * localization for the requested site.
 */
function cascadeMultisiteGlobal(bool $setExists): void
{
    if (! $setExists) {
        GlobalSet::shouldReceive('findByHandle')->with('uams_multisite_settings')->andReturnNull();

        return;
    }

    $set = Mockery::mock(GlobalSetModel::class);
    $set->shouldReceive('in')->andReturnNull();
    GlobalSet::shouldReceive('findByHandle')->with('uams_multisite_settings')->andReturn($set);
}

const CASCADE_EMPTY = [
    'enabled' => false,
    'subject_entry' => null,
    'website_entry' => null,
    'webpage_entry' => null,
    'main_content_entry' => null,
];

/**
 * Call a non-public method of a cascade service that reads no defaults.
 */
function cascadeServiceCall(string $method, mixed ...$args): mixed
{
    return (new ReflectionMethod(SchemaTemplatesCascadeService::class, $method))->invoke(cascadeServiceUnread(), ...$args);
}

it('takes the entry\'s own main content node when it sets one', function (): void {
    $entryData = ['inherit_main_content_entry' => false, 'main_content_entry' => 'entry-main'];

    expect(cascadeServiceCall('resolveMainContentEntry', ['main_content_entry' => 'site-main'], [], [], $entryData, null))->toBe('entry-main');
});

it('reads a level\'s main content node without a subtype', function (): void {
    expect(cascadeServiceCall('mainContentEntryForLevel', ['main_content_entry' => 'level-main'], null))->toBe('level-main');
    expect(cascadeServiceCall('mainContentEntryForLevel', [], null))->toBeNull();
});
