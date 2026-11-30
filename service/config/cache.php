<?php

return [
    'default' => env('CACHE_STORE', 'redis'),
    'stores' => [
        'redis' => [
            'driver' => 'redis',
            'connection' => env('CACHE_REDIS_CONNECTION', 'cache'),
        ],
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
    ],
    // Each app needs its own prefix: all apps share one Redis database for cache. This was
    // copied as 'tags_cache_' from the tags service, so tags, event-planning and
    // investigations read and overwrote each other's entries (plugin registry, partition apps,
    // rate-limit buckets).
    'prefix' => env('CACHE_PREFIX', 'event_planning_cache_'),
];
