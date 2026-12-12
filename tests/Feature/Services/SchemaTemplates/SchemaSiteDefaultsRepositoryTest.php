<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Site;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;

uses(TestCase::class);

/**
 * `SchemaSiteDefaultsRepository` reads and writes each site's Schema Templates defaults in
 * `resources/addons/schema-templates.yaml` (#255 coverage batch 12).
 *
 * The repository writes under `base_path()`, so every test points the base path at a
 * directory of its own and the repository's real file is never read or written.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaSiteDefaultsRepositoryTest.php
 */
beforeEach(function (): void {
    $this->siteDefaultsBase = storage_path('framework/testing/schema-site-defaults-'.uniqid('', true));
    File::ensureDirectoryExists($this->siteDefaultsBase);

    // Keep storage where it is; only base_path() moves
    $this->app->useStoragePath(storage_path());
    $this->app->setBasePath($this->siteDefaultsBase);
});

afterEach(function (): void {
    File::deleteDirectory($this->siteDefaultsBase);
});

/**
 * The defaults file under the test's base path.
 */
function schemaSiteDefaultsFile(): string
{
    return base_path('resources/addons/schema-templates.yaml');
}

/**
 * Write the defaults file by hand.
 */
function schemaSiteDefaultsWrite(string $contents): void
{
    File::ensureDirectoryExists(dirname(schemaSiteDefaultsFile()));
    File::put(schemaSiteDefaultsFile(), $contents);
}

it('reads the base path it was pointed at, not the repository\'s file', function (): void {
    expect(base_path())->toBe($this->siteDefaultsBase)
        ->and(File::exists(schemaSiteDefaultsFile()))->toBeFalse();
});

it('reads one site\'s defaults', function (): void {
    schemaSiteDefaultsWrite(Yaml::dump(['site_defaults' => [
        'news' => ['enabled' => true, 'template' => 'news'],
        'default' => ['enabled' => false],
    ]]));

    $repository = new SchemaSiteDefaultsRepository;

    expect($repository->get('news'))->toBe(['enabled' => true, 'template' => 'news'])
        ->and($repository->get())->toBe(['enabled' => false])
        ->and($repository->get('health'))->toBe([]);
});

it('saves a site\'s defaults, creating the directory and keeping the other sites and keys', function (): void {
    $repository = new SchemaSiteDefaultsRepository;

    $repository->put('news', ['enabled' => true, 'template' => 'news']);

    expect(Yaml::parseFile(schemaSiteDefaultsFile()))->toBe(['site_defaults' => ['news' => ['enabled' => true, 'template' => 'news']]]);

    schemaSiteDefaultsWrite(Yaml::dump(['other_key' => 'kept', 'site_defaults' => ['news' => ['enabled' => true]]]));
    $repository->put('health', ['enabled' => false]);

    expect(Yaml::parseFile(schemaSiteDefaultsFile()))->toBe(['other_key' => 'kept', 'site_defaults' => [
        'news' => ['enabled' => true],
        'health' => ['enabled' => false],
    ]]);
});
