<?php

declare(strict_types=1);

use Tests\TestCase;

use function Pest\Laravel\get;

/**
 * An image is resized only for an address the site signed (#2567).
 *
 * `statamic.assets.image_manipulation.secure` switches the check on. With it off, anyone could ask
 * for any number of sizes, and the pages would look the same.
 *
 * @command  php artisan test --compact tests/Feature/Routing/ImageSignatureTest.php
 */
uses(TestCase::class);

it('refuses an image request without a signature', function (string $path): void {
    $response = get($path);

    $response->assertStatus(400);

    // The message tells this refusal from any other 400, such as an untrusted host
    expect($response->exception?->getMessage())->toBe('Signature is missing.');
})->with([
    'by asset' => '/img/asset/aW1hZ2VzL2JyaWRnZS5qcGc?w=100',
    'by address' => '/img/http/aHR0cHM6Ly9leGFtcGxlLnRlc3QvYnJpZGdlLmpwZw?w=100',
    'by path' => '/img/bridge.jpg?w=100',
])->coversNothing();
