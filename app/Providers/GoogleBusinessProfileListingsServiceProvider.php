<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\GoogleBusinessProfile\Listings\CacheListingCreateQuota;
use App\Services\GoogleBusinessProfile\Listings\GoogleListingTransport;
use App\Services\GoogleBusinessProfile\Listings\ListingEntryMatcher;
use App\Services\GoogleBusinessProfile\Listings\ListingSyncEntries;
use App\Services\GoogleBusinessProfile\Listings\SiteReviewListingLookup;
use Illuminate\Support\ServiceProvider;
use UAMSWeb\Aether\Clinical\Locations\SystemLocationClosures;
use UAMSWeb\Aether\Clinical\Support\ClinicalProviderProfileEligibility;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\FieldMapper;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\Support\ListNormalizer;

/**
 * Supply the shared listing match and HTTP connection to the listings add-on.
 */
final class GoogleBusinessProfileListingsServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        $this->app->bindIf(Transport::class, GoogleListingTransport::class);
        $this->app->bindIf(CreateQuotaStore::class, CacheListingCreateQuota::class);

        $this->app->scoped(Client::class, static function (): Client {
            $credentials = Credentials::fromConfig(config('aether-listings-management.credentials'));
            if (! $credentials->isComplete()) {
                throw new ApiException('Configure the Business Profile credentials before reading Google listings.');
            }

            return new Client($credentials, app(Transport::class));
        });

        $this->app->bind(static function (): Silos {
            $settings = Values::arr(config('aether-listings-management'));
            $host = Values::str(parse_url(Values::str(config('app.url')), PHP_URL_HOST));

            return Silos::fromConfig(
                $settings['silos'] ?? null,
                $settings['modes'] ?? null,
                Mode::isProductionHost($host, Values::str($settings['production_host'] ?? null)),
            );
        });

        $this->app->bind(static function (): ListingEntryMatcher {
            $mapping = Values::arr(config('aether-listings-management.mapping'));

            return new ListingEntryMatcher(new FieldMapper($mapping), app(Silos::class), app(ClinicalProviderProfileEligibility::class), $mapping);
        });

        $this->app->bind(static function (): ListingSyncEntries {
            $mapping = Values::arr(config('aether-listings-management.mapping'));

            return new ListingSyncEntries(
                app(ListingEntryMatcher::class),
                new FieldMapper($mapping),
                app(Silos::class),
                app(SystemLocationClosures::class),
                app(ListNormalizer::class),
                $mapping,
            );
        });

        // Older add-on versions can boot before the review import dependency is upgraded.
        if (interface_exists(ReviewListingLookup::class)) {
            $this->app->bindIf(ReviewListingLookup::class, SiteReviewListingLookup::class);
        }
    }
}
