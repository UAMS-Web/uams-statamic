<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The tags `uams-web/aether-multisite-identities` serves (#2313) stay usable in content.
 *
 * `@default` in `statamic.antlers.allowedContentTags` covers only tags registered from `App\`, so
 * once the add-on's class claims a handle, content parsing refuses it with a logged "Runtime Access
 * Violation" and renders nothing: the schema templates lost `foundingDate` that way. The site's
 * config lists each handle explicitly.
 *
 * @command  php artisan test --compact tests/Feature/Addons/MultisiteIdentitiesContentTagsTest.php
 */
it('serves the handle from the add-on, so the content allow-list must name it', function (string $handle): void {
    expect(app('statamic.tags')[$handle] ?? null)->toStartWith('UAMSWeb\\Aether\\MultisiteIdentities\\Tags\\');
})->with('multisite identity content tags')->coversNothing();

it('lets content parsing run the tag', function (string $handle): void {
    $violations = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$violations): void {
        if (str_contains($logged->message, 'Runtime Access Violation')) {
            $violations[] = $logged->message;
        }
    });

    // Untrusted, as a field with Antlers enabled is parsed
    Antlers::parse('{{ '.$handle.' }}{{ /'.$handle.' }}', []);

    expect($violations)->toBe([]);
})->with('multisite identity content tags')->coversNothing();

it('reads a global value through `get_global` in content', function (): void {
    // The value the organization schema template reads for `foundingDate`
    $out = (string) Antlers::parse(
        '{{ get_global handle="uams_multisite_settings" var="founding_date" site="default" }}',
        [],
    );

    expect(trim($out))->toBe('1879-09-26');
})->coversNothing();

dataset('multisite identity content tags', [
    'footer_logo',
    'get_global',
    'get_schema_logo_urls',
    'global_origin',
    'logo_raster_fallback',
]);
