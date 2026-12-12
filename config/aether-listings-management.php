<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Listing Sync
    |--------------------------------------------------------------------------
    |
    | Turns on the listing sync from entry events, which the add-on leaves off:
    | saving a published location or provider, or reaching its publication
    | time, queues a sync of its listings (#2004). Set
    | `BUSINESS_PROFILE_SYNC_ENABLED=false` to turn it off. A silo still writes
    | nothing until it has a mode, so the modes decide whether a queued job
    | does nothing, runs dry or writes live.
    |
    | The other keys repeat the add-on's defaults. They are listed because this
    | array replaces the add-on's whole `sync` array rather than merging into
    | it, so a key left out would be lost. Every other section keeps the
    | add-on's default.
    |
    */

    'sync' => [
        'enabled' => env('BUSINESS_PROFILE_SYNC_ENABLED', true),
        // The most jobs a queue-all starts in a minute
        'per_minute' => 4,
        'queue' => [
            'connection' => env('BUSINESS_PROFILE_SYNC_QUEUE_CONNECTION'),
            'name' => env('BUSINESS_PROFILE_SYNC_QUEUE'),
        ],
    ],

];
