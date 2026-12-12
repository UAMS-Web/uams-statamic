<?php

declare(strict_types=1);

use Illuminate\Cache\FileStore;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

covers(SchemaOutputService::class);

it('composes once for overlapping requests after clearing the schema cache, and the other request emits no JSON-LD', function (): void {
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/schema-concurrency-'.bin2hex(random_bytes(8));
    $files->makeDirectory($directory, 0700);
    $cache = new FileStore($files, $directory.'/cache');
    $files->put($directory.'/worker.php', '<?php'.PHP_EOL.concurrentSchemaWorker());

    $worker = static function (string $name, string $title) use ($directory): Process {
        return new Process([PHP_BINARY, $directory.'/worker.php', dirname(__DIR__, 4), $directory, $name, $title], timeout: 60);
    };

    $first = $worker('first', 'Updated title');
    $second = $worker('second', 'Updated title');

    try {
        $original = $worker('original', 'Original title')->mustRun()->getOutput();
        expect(json_decode($original, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'status' => 200,
            'title' => 'Original title',
        ]);
        expect($cache->flush())->toBeTrue();

        // Start the second request only once the first holds the rebuild lock and is composing.
        $first->start();
        $deadline = hrtime(true) + 20_000_000_000;
        while (! is_file($directory.'/first.ready')) {
            Assert::assertTrue($first->isRunning(), 'The first request ended before composing: '.$first->getErrorOutput());
            Assert::assertLessThan($deadline, hrtime(true), 'The first request did not reach cold composition.');
            usleep(10_000);
        }

        $second->run();
        $first->wait();

        Assert::assertTrue($second->isSuccessful(), $second->getErrorOutput());
        expect(json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'status' => 200,
            'title' => null,
            'lookups' => 0,
            'schema' => null,
        ]);

        Assert::assertTrue($first->isSuccessful(), $first->getErrorOutput());
        $output = json_decode($first->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($output);
        expect($output)->toMatchArray(['status' => 200, 'title' => 'Updated title']);
        expect($output['lookups'])->toBe(1, 'The cold request should resolve the repeated field definition only once.');

        $cached = $worker('cached', 'Unused title')->mustRun()->getOutput();
        expect(json_decode($cached, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'status' => 200,
            'title' => 'Updated title',
            'lookups' => 0,
        ]);
    } finally {
        $first->stop(0);
        $second->stop(0);
        $files->deleteDirectory($directory);
    }
});

function concurrentSchemaWorker(): string
{
    return <<<'PHP_WORKER'
        use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
        use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
        use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
        use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
        use UAMSWeb\Aether\Schema\Templates\SchemaFieldRepository;
        use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
        use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
        use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
        use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
        use Illuminate\Cache\FileStore;
        use Illuminate\Cache\Repository;
        use Illuminate\Config\Repository as Config;
        use Illuminate\Filesystem\Filesystem;
        use Illuminate\Foundation\Application;
        use Illuminate\Http\Request;
        use Illuminate\Routing\CallableDispatcher;
        use Illuminate\Routing\Contracts\CallableDispatcher as DispatcherContract;
        use Illuminate\Routing\Router;
        use Illuminate\Support\Facades\Facade;
        use Statamic\Entries\Entry;
        use Statamic\Facades\Site;
        use Statamic\Fields\Field;
        use Statamic\Fields\FieldRepository;
        use Statamic\Sites\Site as SiteModel;
        use Statamic\Sites\Sites;
        use Symfony\Component\HttpFoundation\Response;

        [$script, $root, $directory, $name, $title] = $argv;
        require $root.'/vendor/autoload.php';

        $app = new Application($root);
        Facade::setFacadeApplication($app);
        $app->instance('config', new Config([
            'schema_templates' => ['json_ld_cache' => ['bust_cache_key' => 'schema-bust']],
        ]));
        $app->instance('cache', new Repository(new FileStore(new Filesystem, $directory.'/cache')));
        $app->bind(DispatcherContract::class, CallableDispatcher::class);

        $site = Mockery::mock(SiteModel::class);
        $site->shouldReceive('handle')->andReturn('default');
        $sites = Mockery::mock(Sites::class);
        $sites->shouldReceive('current')->andReturn($site);
        Site::swap($sites);

        $lookups = 0;
        $base = Mockery::mock(FieldRepository::class);
        $base->shouldReceive('find')->with('common.title')->andReturnUsing(function () use (&$lookups): Field {
            $lookups++;

            return new Field('title', ['type' => 'text']);
        });

        $app->singleton(FieldRepository::class, static fn () => $base);
        $app->extend(FieldRepository::class, static fn (FieldRepository $repository): SchemaFieldRepository => new SchemaFieldRepository($repository));
        $repository = $app->make(FieldRepository::class);
        $entity = (new Entry)->id('home')->locale('default');

        $cascade = Mockery::mock(SchemaTemplatesCascadeService::class);
        $cascade->shouldReceive('resolve')->andReturn([
            'enabled' => true,
            'subject_entry' => 'subject',
            'website_entry' => null,
            'webpage_entry' => null,
            'main_content_entry' => null,
        ]);

        $deduplication = new SchemaJsonLdAtIdDeduplication;
        $service = Mockery::mock(SchemaOutputService::class, [
            $cascade,
            Mockery::mock(SchemaClassificationsIdentifiersMerger::class),
            $deduplication,
            new SchemaJsonLdSchemaObjectEmissionCoordinator($deduplication),
            new JsonLdCompositionProfiler,
            Mockery::mock(MedicalOrganizationSubtypeAtTypeResolver::class),
            Mockery::mock(PodcastEpisodeAtTypeResolver::class),
        ])->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('resolveEntity')->andReturn($entity);
        $service->shouldReceive('schemaObjectEntryToNode')->andReturnUsing(
            static function () use ($directory, $name, $repository, $title): array {
                if ($name === 'second') {
                    throw new RuntimeException('The second request composed while the first held the rebuild lock.');
                }

                if ($name === 'first') {
                    // Reach this point holding the rebuild lock, and keep holding it
                    // until the second request has missed the cache and finished.
                    touch($directory.'/first.ready');
                    $deadline = hrtime(true) + 20_000_000_000;
                    while (! is_file($directory.'/second.done')) {
                        if (hrtime(true) >= $deadline) {
                            throw new RuntimeException('The second request did not finish while the first composed.');
                        }

                        usleep(10_000);
                    }
                }

                $repository->find('common.title');
                $repository->find('common.title');

                return ['@type' => 'WebPage', '@id' => 'https://example.test/#home', 'name' => $title];
            }
        );

        $request = Request::create('/');
        $app->instance('request', $request);
        $router = new Router($app['events'], $app);
        $router->get('/', static fn () => new Response($service->outputForCurrentContext()));
        $response = $router->dispatch($request);
        $graph = preg_match('~<script type="application/ld\+json">\s*(.*?)\s*</script>~s', (string) $response->getContent(), $match) === 1
            ? json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)
            : null;
        echo json_encode([
            'status' => $response->getStatusCode(),
            'title' => $graph['@graph'][0]['name'] ?? null,
            'lookups' => $lookups,
            'schema' => $graph,
        ], JSON_THROW_ON_ERROR);
        touch($directory.'/'.$name.'.done');
        Mockery::close();
        PHP_WORKER;
}
