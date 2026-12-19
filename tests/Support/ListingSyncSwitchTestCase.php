<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;

/**
 * Boots the application with the listing sync switch as a test names it (#2004).
 *
 * `uams-web/aether-listings-management` registers its entry listener in
 * `bootAddon()` only when `aether-listings-management.sync.enabled` is on, so
 * the switch has to be set before the application boots: changing the config
 * afterwards registers nothing and removes nothing. This base sets or unsets
 * `BUSINESS_PROFILE_SYNC_ENABLED` before `parent::setUp()` and puts it back
 * after `parent::tearDown()`, so no later test boots with it.
 *
 * It then gives the test a `dry-run` silo, the location and provider
 * collections, and a queue connection that keeps jobs, which is what the
 * add-on's listener needs before it queues anything.
 */
class ListingSyncSwitchTestCase extends StacheIsolatedTestCase
{
    /** The environment variable the add-on's switch reads in the site's config. */
    public const string SWITCH = 'BUSINESS_PROFILE_SYNC_ENABLED';

    /** The value the application boots with, or null to boot with the variable unset. */
    protected const ?string SWITCH_VALUE = null;

    private string|false $previousSwitch = false;

    private bool $hadEnvSwitch = false;

    private bool $hadServerSwitch = false;

    protected function setUp(): void
    {
        $this->previousSwitch = getenv(self::SWITCH);
        $this->hadEnvSwitch = array_key_exists(self::SWITCH, $_ENV);
        $this->hadServerSwitch = array_key_exists(self::SWITCH, $_SERVER);

        self::setSwitch(static::SWITCH_VALUE);

        parent::setUp();

        foreach (['clinical_locations', 'people'] as $handle) {
            $collection = Collection::make($handle);
            $collection->sites(['default']);
            $collection->save();
        }

        config()->set([
            'aether-listings-management.state_path' => $this->fakeStacheDirectory.'/listing-state',
            'aether-listings-management.silos' => ['uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']]],
            'aether-listings-management.modes' => ['uams' => 'dry-run'],
            // The suite's default connection runs jobs in place, which the add-on refuses to queue on
            'aether-listings-management.sync.queue.connection' => 'database',
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->previousSwitch === false) {
            putenv(self::SWITCH);
        } else {
            putenv(self::SWITCH.'='.$this->previousSwitch);
        }

        unset($_ENV[self::SWITCH], $_SERVER[self::SWITCH]);

        if ($this->hadEnvSwitch && $this->previousSwitch !== false) {
            $_ENV[self::SWITCH] = $this->previousSwitch;
        }

        if ($this->hadServerSwitch && $this->previousSwitch !== false) {
            $_SERVER[self::SWITCH] = $this->previousSwitch;
        }
    }

    /**
     * Set the switch for the next boot, or unset it with null.
     *
     * Laravel keeps one environment repository for the whole process, and its
     * writer lets the `.env` file overwrite any variable that file set at an
     * earlier boot. `.env.example` sets the switch to `true`, so once a test in
     * the process has booted with the switch unset, every later boot puts
     * `true` back over a value set here (#2021). Dropping the repository makes
     * the next boot build a new one that has loaded nothing from the file, so
     * the value set here wins.
     */
    public static function setSwitch(?string $value): void
    {
        if ($value === null) {
            putenv(self::SWITCH);
            unset($_ENV[self::SWITCH], $_SERVER[self::SWITCH]);
        } else {
            putenv(self::SWITCH.'='.$value);
            $_ENV[self::SWITCH] = $_SERVER[self::SWITCH] = $value;
        }

        new ReflectionProperty(Env::class, 'repository')->setValue(null, null);
    }

    /**
     * Save a published entry through Statamic, so `EntrySaved` fires.
     *
     * `SyncListingEntry` is unique until it is processed, and its lock lives in
     * the default cache store for at least 30 minutes. Under `Bus::fake()` the
     * job never runs, so the lock outlives the test, and in the suite's `file`
     * store it outlives the process too: a second run within the half hour
     * dispatches nothing for the same entry id (#2032). The lock is released
     * first, so each save starts from no lock.
     */
    protected function saveListingEntry(string $collection, string $slug): Entry
    {
        new UniqueLock(Cache::store())->release(new SyncListingEntry($collection.'-'.$slug));

        $entry = new Entry;
        $entry->collection($collection);
        $entry->id($collection.'-'.$slug);
        $entry->locale('default');
        $entry->slug($slug);
        $entry->published(true);
        $entry->data(['title' => ucfirst($slug)]);
        $entry->save();

        return $entry;
    }
}
