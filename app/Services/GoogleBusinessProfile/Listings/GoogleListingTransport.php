<?php

declare(strict_types=1);

namespace App\Services\GoogleBusinessProfile\Listings;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;

/**
 * Run listing HTTP requests through Laravel with bounded timeouts.
 */
final readonly class GoogleListingTransport implements Transport
{
    public function __construct(private Factory $http) {}

    /** @param array<string, string> $headers */
    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        try {
            $response = $this->http->withHeaders($headers)->connectTimeout(5)->timeout(20)->withoutRedirecting()
                ->send($method, $url, $body === null ? [] : ['body' => $body]);
        } catch (ConnectionException) {
            return new HttpResponse(0, 'Could not connect to Google.');
        }

        return new HttpResponse($response->status(), $response->body());
    }
}
