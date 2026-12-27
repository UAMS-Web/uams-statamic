<?php

declare(strict_types=1);

use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Tests for resources/views/partials/calculator.antlers.html and its
 * calculator_variable partial: calculators on one page that share a variable
 * still give every input its own `id`, and every label names its own input.
 *
 * @command php artisan test --compact tests/Feature/Views/CalculatorInputLabelsTest.php
 */
function renderCalculatorEntry(string $id): string
{
    $entry = (new StatamicEntry)->set('parts', [
        ['id' => 'row-weight', 'handle' => 'weight', 'label' => 'Weight', 'kind' => 'input', 'unit' => 'kg'],
        [
            'id' => 'row-age',
            'handle' => 'age',
            'label' => 'Age',
            'kind' => 'input',
            'split' => [
                ['id' => 'split-weeks', 'handle' => 'weeks', 'label' => 'Weeks', 'strategy' => 'integer'],
                ['id' => 'split-days', 'handle' => 'days', 'label' => 'Days', 'strategy' => 'fractional_times', 'unit' => 'd'],
            ],
        ],
    ]);

    Entry::shouldReceive('find')->with($id)->andReturn($entry);

    return (string) Antlers::parse('{{ partial:partials/calculator }}', ['id' => $id], true);
}

it('gives every input its own id when two calculators share their variables', function () {
    $html = renderCalculatorEntry('kirk').renderCalculatorEntry('spock');

    preg_match_all('/<(?:input|div)\s[^>]*?\bid="([^"]+)"/', $html, $ids);
    preg_match_all('/<label for="([^"]+)"/', $html, $labels);

    expect($ids[1])->toHaveCount(8)
        ->and(array_unique($ids[1]))->toHaveCount(8)
        ->and($labels[1])->toBe([
            'calculator-kirk-weeks',
            'calculator-kirk-days',
            'calculator-kirk-weight',
            'calculator-spock-weeks',
            'calculator-spock-days',
            'calculator-spock-weight',
        ]);
})->coversNothing();

it('names a split variable as a group', function () {
    $html = renderCalculatorEntry('kirk');

    expect($html)->toContain('id="calculator-kirk-age-label"')
        ->toMatch('/role="group"\s+aria-labelledby="calculator-kirk-age-label"/');
})->coversNothing();

it('describes each input that has a unit by that unit', function () {
    $html = renderCalculatorEntry('kirk');

    preg_match_all('/<input\s[^>]*?\bid="([^"]+)"[^>]*?\baria-describedby="([^"]+)"/', $html, $described);
    preg_match_all('/<span id="([^"]+)" class="input-group-text">([^<]+)</', $html, $units);

    expect(array_combine($described[1], $described[2]))->toBe([
        'calculator-kirk-days' => 'calculator-kirk-days-unit',
        'calculator-kirk-weight' => 'calculator-kirk-weight-unit',
    ])->and(array_combine($units[1], $units[2]))->toBe([
        'calculator-kirk-days-unit' => 'd',
        'calculator-kirk-weight-unit' => 'kg',
    ]);
})->coversNothing();

it('has one empty status text for the answer', function () {
    expect(substr_count(
        renderCalculatorEntry('kirk'),
        '<div class="sr-only" role="status" data-calculator-status></div>'
    ))->toBe(1);
})->coversNothing();
