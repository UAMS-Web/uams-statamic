<?php

declare(strict_types=1);

use App\Services\SchemaTemplates\SchemaFieldRepository;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Assert;
use Statamic\Fields\Field;
use Statamic\Fields\FieldRepository;

uses(MockeryPHPUnitIntegration::class);

covers(SchemaFieldRepository::class);

it('copies field prototypes and caches misses only until the schema render ends', function (): void {
    $base = Mockery::mock(FieldRepository::class);
    $base->shouldReceive('find')->with('common.title')->twice()
        ->andReturn(new Field('title', ['type' => 'text']), new Field('title', ['type' => 'textarea']));
    $base->shouldReceive('find')->with('common.absent')->once()->andReturnNull();

    $originalContainer = Container::getInstance();
    $container = new Container;
    Container::setInstance($container);
    $container->instance('request', Request::create('/'));

    try {
        $repository = new SchemaFieldRepository($base);
        $scope = SchemaFieldRepository::beginRender();
        expect($scope)->not->toBeNull()
            ->and(SchemaFieldRepository::beginRender())->toBeNull();

        $first = $repository->find('common.title');
        Assert::assertInstanceOf(Field::class, $first);
        $first->setConfig(['type' => 'hidden']);
        $second = $repository->find('common.title');
        expect($second)->not->toBe($first)
            ->and($second?->type())->toBe('text')
            ->and($repository->find('common.absent'))->toBeNull()
            ->and($repository->find('common.absent'))->toBeNull();

        SchemaFieldRepository::endRender($scope);
        expect($repository->find('common.title')?->type())->toBe('textarea');
    } finally {
        Container::setInstance($originalContainer);
    }
});
