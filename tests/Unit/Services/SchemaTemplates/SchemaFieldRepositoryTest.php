<?php

declare(strict_types=1);

use App\Providers\SchemaTemplatesServiceProvider;
use App\Services\SchemaTemplates\JsonLdCompositionProfiler;
use App\Services\SchemaTemplates\MedicalOrganizationSubtypeAtTypeResolver;
use App\Services\SchemaTemplates\PodcastEpisodeAtTypeResolver;
use App\Services\SchemaTemplates\SchemaClassificationsIdentifiersMerger;
use App\Services\SchemaTemplates\SchemaJsonLdAtIdDeduplication;
use App\Services\SchemaTemplates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use App\Services\SchemaTemplates\SchemaOutputService;
use App\Services\SchemaTemplates\SchemaTemplatesCascadeService;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Assert;
use Statamic\Contracts\Entries\Entry;
use Statamic\Fields\Field;
use Statamic\Fields\FieldRepository;

uses(MockeryPHPUnitIntegration::class);

covers(SchemaOutputService::class);

it('reuses field definitions and misses only during schema composition', function (): void {
    $reads = [];
    $base = Mockery::mock(FieldRepository::class);
    $base->shouldReceive('find')->andReturnUsing(function (string $name) use (&$reads): ?Field {
        $reads[$name] = ($reads[$name] ?? 0) + 1;

        return $name === 'common.title'
            ? new Field('title', ['type' => $reads[$name] === 1 ? 'text' : 'textarea'])
            : null;
    });

    $originalContainer = Container::getInstance();
    $container = new Application(dirname(__DIR__, 4));

    try {
        $container->instance('request', Request::create('/'));
        $container->singleton(FieldRepository::class, static fn (): FieldRepository => $base);
        (new SchemaTemplatesServiceProvider($container))->register();
        $repository = $container->make(FieldRepository::class);

        $profiler = Mockery::mock(JsonLdCompositionProfiler::class);
        $profiler->shouldReceive('enabled')->andReturnFalse();
        $profiler->shouldReceive('reset', 'finalize');

        $service = Mockery::mock(SchemaOutputService::class, [
            Mockery::mock(SchemaTemplatesCascadeService::class),
            Mockery::mock(SchemaClassificationsIdentifiersMerger::class),
            Mockery::mock(SchemaJsonLdAtIdDeduplication::class),
            new SchemaJsonLdSchemaObjectEmissionCoordinator(new SchemaJsonLdAtIdDeduplication),
            $profiler,
            Mockery::mock(MedicalOrganizationSubtypeAtTypeResolver::class),
            Mockery::mock(PodcastEpisodeAtTypeResolver::class),
        ])->makePartial()->shouldAllowMockingProtectedMethods();

        $service->shouldReceive('schemaObjectEntryToNode')->once()->andReturnUsing(function () use ($repository, &$reads): ?array {
            $first = $repository->find('common.title');
            Assert::assertInstanceOf(Field::class, $first);
            $first->setConfig(['type' => 'hidden']);
            $second = $repository->find('common.title');

            Assert::assertSame(1, $reads['common.title'], 'JSON-LD composition should look up a repeated field definition once.');
            expect($second)->not->toBe($first)
                ->and($second?->type())->toBe('text')
                ->and($repository->find('common.absent'))->toBeNull()
                ->and($repository->find('common.absent'))->toBeNull();
            Assert::assertSame(1, $reads['common.absent'], 'JSON-LD composition should look up a missing field definition once.');

            return null;
        });

        $compose = new ReflectionMethod(SchemaOutputService::class, 'composeJsonLdOutputScriptTagForResolvedSlots');
        expect($compose->invoke($service, Mockery::mock(Entry::class), 'subject', null, null, null))->toBe('');
        expect($repository->find('common.title')?->type())->toBe('textarea');
        expect($reads['common.title'])->toBe(2);
    } finally {
        Container::setInstance($originalContainer);
    }
});
