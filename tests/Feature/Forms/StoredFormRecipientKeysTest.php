<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\Support\FormsSubmodule;
use Tests\TestCase;

/**
 * Every stored form names a notification recipient the site configures (#2566).
 *
 * A form's To reads `{{ config:forms.recipients.<key> }}`. A key that `config/forms.php` does not
 * hold resolves to nothing, so the office gets no email and no error says why.
 *
 * @command  php artisan test --compact tests/Feature/Forms/StoredFormRecipientKeysTest.php
 */
uses(TestCase::class);

it('names only configured recipients, each declared in the example environment file', function (): void {
    FormsSubmodule::skipUnlessInitialized();

    $configured = array_keys(mustBeArray(config('forms.recipients'), 'the configured recipients'));
    $example = File::get(base_path('.env.example'));

    $read = 0;
    $unconfigured = [];
    $undeclared = [];

    foreach (File::glob(resource_path('forms/*.yaml')) as $path) {
        $path = mustBeString($path, 'a stored form path');

        preg_match_all('/config:forms\.recipients\.([a-z0-9_]+)/', File::get($path), $matches);

        foreach (array_unique($matches[1]) as $key) {
            $read++;
            $name = basename($path).': '.$key;

            if (! in_array($key, $configured, true)) {
                $unconfigured[] = $name;
            }

            // The variable the key is read from, uncommented and with a value to replace
            if (preg_match('/^FORM_RECIPIENT_'.strtoupper($key).'=\S/m', $example) !== 1) {
                $undeclared[] = $name;
            }
        }
    }

    expect($unconfigured)->toBe([])
        ->and($undeclared)->toBe([]);

    // The forms were there and named recipients, so the loop above checked something
    expect($read)->toBeGreaterThan(0);
})->coversNothing();
