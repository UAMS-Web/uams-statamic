<?php

declare(strict_types=1);

/**
 * Pins where the importer's list of shared WordPress accounts comes from.
 *
 * The file is required by path rather than read through `config()`, so the test needs
 * no booted container and reads the variable each time.
 */

/**
 * The `shared_author_emails` value with the environment variable set as given.
 *
 * @param  ?string  $value  The variable's value, or null to unset it
 * @return mixed The configured value
 */
function sharedAuthorEmailsWith(?string $value): mixed
{
    $name = 'WORDPRESS_IMPORT_SHARED_AUTHOR_EMAILS';
    $previous = $_SERVER[$name] ?? null;
    $previousEnv = $_ENV[$name] ?? null;
    unset($_SERVER[$name], $_ENV[$name]);

    if ($value !== null) {
        $_SERVER[$name] = $value;
    }

    try {
        $config = require dirname(__DIR__, 2).'/config/wordpress-import.php';
    } finally {
        // Put the variable back as it was, for the tests that follow
        unset($_SERVER[$name]);

        if ($previous !== null) {
            $_SERVER[$name] = $previous;
        }

        if ($previousEnv !== null) {
            $_ENV[$name] = $previousEnv;
        }
    }

    return \is_array($config) ? ($config['shared_author_emails'] ?? null) : null;
}

it('reads the shared WordPress accounts from the environment', function (): void {
    expect(sharedAuthorEmailsWith('office@example.test, desk@example.test'))
        ->toBe('office@example.test, desk@example.test');
})->coversNothing();

it('names no shared account when the variable is unset', function (): void {
    expect(sharedAuthorEmailsWith(null))->toBe('');
})->coversNothing();
