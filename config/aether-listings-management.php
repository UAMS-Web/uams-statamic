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

    /*
    |--------------------------------------------------------------------------
    | Silos
    |--------------------------------------------------------------------------
    |
    | One silo per brand whose listings the site manages, each with the Google
    | account group for its provider listings and the one for its location
    | listings (#423). The three brands are the ones the WordPress sync served:
    | UAMS (a location whose brand toggle is off), Arkansas Children's and
    | Baptist Health, keyed by the slug of the brand organization a location
    | chooses. The account groups (`accounts/<id>`) come from the environment
    | and are never committed. A silo whose group is unset is reported by the
    | sync rather than skipped.
    |
    | No mode is set here, so every silo is off until one is chosen on the
    | add-on's settings page in the Control Panel. A mode chosen there takes
    | effect on the next run, and a silo set to live runs as a dry run on any
    | host but `BUSINESS_PROFILE_PRODUCTION_HOST`, and on that host too until
    | the marker file `BUSINESS_PROFILE_PRODUCTION_MARKER` names is in place.
    |
    */

    'silos' => [
        'uams' => [
            'brand' => null,
            'accounts' => [
                'provider' => env('BUSINESS_PROFILE_UAMS_PROVIDER_ACCOUNT', ''),
                'location' => env('BUSINESS_PROFILE_UAMS_LOCATION_ACCOUNT', ''),
            ],
        ],
        'arkansas-childrens' => [
            'brand' => 'arkansas-childrens',
            'accounts' => [
                'provider' => env('BUSINESS_PROFILE_ARKANSAS_CHILDRENS_PROVIDER_ACCOUNT', ''),
                'location' => env('BUSINESS_PROFILE_ARKANSAS_CHILDRENS_LOCATION_ACCOUNT', ''),
            ],
        ],
        'baptist-health' => [
            'brand' => 'baptist-health',
            'accounts' => [
                'provider' => env('BUSINESS_PROFILE_BAPTIST_HEALTH_PROVIDER_ACCOUNT', ''),
                'location' => env('BUSINESS_PROFILE_BAPTIST_HEALTH_LOCATION_ACCOUNT', ''),
            ],
        ],
    ],

];
