<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| UAMS Health Talk source
|--------------------------------------------------------------------------
|
| `uams-web/aether-media-embeds` runs the Health Talk sync and supplies every
| other `uams_health_talk` setting (#2329). Its source addresses default to
| empty, and an empty feed address schedules nothing, so the site keeps the
| DoctorPodcasting addresses here. Laravel merges a package's config one key
| deep, so this file holds the whole `source` group, defaults included.
|
| Both endpoints are public and unauthenticated. `item_url` takes the feed
| item's `<customid>`. An enclosure outside `audio_url_prefix` is not stored.
|
*/

return [
    'source' => [
        'feed_url' => (string) env('HEALTH_TALK_FEED_URL', 'https://support.doctorpodcasting.com/podcastfeed/287'),
        'item_url' => (string) env('HEALTH_TALK_ITEM_URL', 'https://support.doctorpodcasting.com/client/uams/item/%s'),
        'timeout' => (int) env('HEALTH_TALK_TIMEOUT', 30),
        'pause_ms' => (int) env('HEALTH_TALK_PAUSE_MS', 500),
        'audio_url_prefix' => (string) env('HEALTH_TALK_AUDIO_URL_PREFIX', 'https://support.doctorpodcasting.com/'),
    ],
];
