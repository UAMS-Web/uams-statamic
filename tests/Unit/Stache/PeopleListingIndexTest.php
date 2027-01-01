<?php

declare(strict_types=1);

use App\Stache\PeopleListingIndex;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;

uses(MockeryPHPUnitIntegration::class);

covers(PeopleListingIndex::class);

it('reads listing fields without consulting the entry blueprint', function (string $field, mixed $stored, mixed $expected): void {
    $entry = Mockery::mock(Entry::class);
    $entry->shouldNotReceive('blueprint');
    $entry->shouldNotReceive('getQueryableValue');
    $entry->shouldReceive('value')->once()->with($field)->andReturn($stored);

    expect((new PeopleListingIndex(null, $field))->getItemValue($entry))->toBe($expected);
})->with([
    'normal entry' => ['redirect', null, null],
    'redirect entry' => ['redirect', '/replacement', '/replacement'],
    'ungrouped entry' => ['people_groups', null, null],
    'empty group selection' => ['people_groups', [], null],
    'single imported group' => ['people_groups', 'group-a', ['group-a']],
    'multiple groups' => ['people_groups', ['group-a', null, 'group-b'], [0 => 'group-a', 2 => 'group-b']],
    'stored sort text' => ['sort_text_alpha', 'Example, A', 'Example, A'],
    'stored title' => ['title', 'A. Example', 'A. Example'],
]);
