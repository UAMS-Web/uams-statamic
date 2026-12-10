<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SchemaTemplates\SchemaJsonLdOutputCache;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Artisan command that clears the schema JSON-LD output cache, last-good copies
 * included.
 *
 * Matches the Statamic control panel **Clear** action so operators can invalidate
 * cached JSON-LD script payloads from CI or a shell without opening the CP.
 */
#[Description('Clear the schema JSON-LD output cache, previous copies included (same as CP Clear)')]
#[Signature('schema-templates:clear-json-ld-cache')]
class SchemaTemplatesClearJsonLdCache extends Command
{
    /**
     * Rotate the bust generation and the clear epoch so every page composes its
     * JSON-LD fresh on its next request.
     *
     * @return int Laravel `Command::SUCCESS` after the clear completes
     */
    public function handle(): int
    {
        // Resolve the cache helper from the container
        $cache = app(SchemaJsonLdOutputCache::class);

        // Rotate the bust generation and the clear epoch, and persist last bump metadata
        $cache->clear();

        // Report success for operators and automation logs
        $this->info('Schema JSON-LD cache cleared, previous copies included.');

        // Unset local variables to free up memory
        unset(
            $cache
        );

        // Return success
        return self::SUCCESS;
    }
}
