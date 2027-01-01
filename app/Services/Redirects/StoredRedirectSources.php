<?php

declare(strict_types=1);

namespace App\Services\Redirects;

use UAMSWeb\Aether\Redirects\Services\MarketingRedirectStore;
use UAMSWeb\Aether\Redirects\Support\RedirectSource;

/**
 * Tells a redirect generator which addresses already have a rule, so that it leaves
 * a stored rule, a hand-written one included, as it is.
 */
class StoredRedirectSources
{
    /**
     * @param  MarketingRedirectStore  $store  Reads the stored rules.
     */
    public function __construct(private readonly MarketingRedirectStore $store) {}

    /**
     * The comparison keys of the literal sources that already have a rule, keyed by themselves.
     *
     * @return array<string, string>
     */
    public function keys(): array
    {
        $keys = [];

        foreach ($this->store->all() as $row) {
            $source = $row['source'] ?? null;

            // A pattern is not an address, and a literal rule is matched before any pattern
            if (\is_string($source) && ! ($row['use_regex'] ?? false)) {
                $key = RedirectSource::collisionKey($source);
                $keys[$key] = $key;
            }
        }

        return $keys;
    }
}
