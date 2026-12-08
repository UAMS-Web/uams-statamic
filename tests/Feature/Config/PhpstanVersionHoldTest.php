<?php

declare(strict_types=1);

/**
 * Pins the direct `phpstan/phpstan` requirement that holds it below 2.4 (#1890).
 *
 * `composer stan` runs out of memory on PHPStan 2.4.0. PHPStan reaches this project only
 * through other packages' requirements, so the Dependabot `ignore` entry cannot hold it:
 * a group update moves it as a transitive dependency. The direct `require-dev` entry is
 * what binds the resolver. Remove this test with the requirement and the Dependabot
 * entries when a PHPStan release runs `composer stan` within the memory limit.
 *
 * @command  php artisan test --compact tests/Feature/Config/PhpstanVersionHoldTest.php
 */
it('requires phpstan/phpstan below 2.4 directly, and locks a 2.3 release', function (): void {
    $root = dirname(__DIR__, 3);

    /** @var array{require-dev?: array<string, string>} $composer */
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['require-dev']['phpstan/phpstan'] ?? null)->toBe('<2.4');

    /** @var array{packages-dev: list<array{name: string, version: string}>} $lock */
    $lock = json_decode((string) file_get_contents($root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);

    $locked = array_values(array_filter($lock['packages-dev'], fn (array $package): bool => $package['name'] === 'phpstan/phpstan'));

    expect($locked)->toHaveCount(1)
        ->and($locked[0]['version'])->toStartWith('2.3.');
})->coversNothing();
