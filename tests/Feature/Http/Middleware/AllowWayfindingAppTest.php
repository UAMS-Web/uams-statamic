<?php

declare(strict_types=1);

use App\Http\Middleware\AllowWayfindingApp;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Which addresses may read the campus wayfinding endpoints from a browser (#2466).
 *
 * @command php artisan test --compact tests/Feature/Http/Middleware/AllowWayfindingAppTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(AllowWayfindingApp::class);

// The endpoints count requests by visitor address, and the count outlives a test
beforeEach(function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.'.random_int(0, 255).'.'.random_int(1, 254)]);
});

dataset('wayfinding app addresses', [
    'Android' => ['https://localhost'],
    'iPhone' => ['capacitor://localhost'],
]);

it('lets the app read each endpoint', function (string $origin, string $endpoint, int $status): void {
    $response = $this->getJson('/!/aether-campus-wayfinding/'.$endpoint, ['Origin' => $origin]);

    $response->assertStatus($status)
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeader('Access-Control-Expose-Headers', 'Retry-After')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');

    // Without this, a shared cache could give one address the answer meant for another
    expect($response->baseResponse->getVary())->toContain('Origin');
})->with('wayfinding app addresses')->with([
    'places' => ['places', 200],
    'anchors' => ['anchors', 200],
    'beacons' => ['beacons', 200],
    'a route request that names no places' => ['route', 422],
]);

it('lets the app read when it may ask again', function (string $origin): void {
    config(['aether-campus-wayfinding.routing.rate_limit' => 1]);
    $this->getJson('/!/aether-campus-wayfinding/places', ['Origin' => $origin])->assertOk();

    $response = $this->getJson('/!/aether-campus-wayfinding/places', ['Origin' => $origin]);

    $response->assertTooManyRequests()
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeader('Access-Control-Expose-Headers', 'Retry-After')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
    expect($response->headers->get('Retry-After'))->toBeNumeric();
})->with('wayfinding app addresses');

it('answers the app\'s preflight request', function (string $origin): void {
    $this->call('OPTIONS', '/!/aether-campus-wayfinding/places', server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-warp-factor',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeader('Access-Control-Allow-Methods', 'GET')
        ->assertHeader('Access-Control-Allow-Headers', 'x-warp-factor')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
})->with('wayfinding app addresses');

it('names no other address', function (string $origin): void {
    $this->getJson('/!/aether-campus-wayfinding/places', ['Origin' => $origin])
        ->assertOk()
        ->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertHeaderMissing('Access-Control-Expose-Headers');

    $this->call('OPTIONS', '/!/aether-campus-wayfinding/places', server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ])->assertHeaderMissing('Access-Control-Allow-Origin');
})->with([
    'another site' => ['https://romulan.example'],
    'the app\'s address without encryption' => ['http://localhost'],
    'the app\'s address on another port' => ['https://localhost:8443'],
]);

it('leaves a page outside the endpoints as it was', function (): void {
    $request = Request::create('/bridge', server: ['HTTP_ORIGIN' => 'https://localhost']);

    $response = (new AllowWayfindingApp)->handle($request, static fn (): Response => new Response('Bridge'));

    expect($response->getContent())->toBe('Bridge')
        ->and($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($response->headers->has('Vary'))->toBeFalse();
});

it('leaves the API open to every address', function (string $origin): void {
    $this->call('OPTIONS', '/api/v1/find-a-doc/providers', server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', '*');
})->with([
    'the app' => ['https://localhost'],
    'another site' => ['https://enterprise.example'],
]);
