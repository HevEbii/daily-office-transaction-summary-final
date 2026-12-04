<?php

// Week 14 (DR-10): only configured web origins get CORS approval; "*" is never
// used. The bearer token is the only credential, so no cookies are allowed.
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('DOTS_ALLOWED_ORIGINS', 'http://localhost:5000'))),
        fn ($o) => $o !== '' && $o !== '*')),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Request-Id'],
    'exposed_headers' => ['X-Request-Id'],
    'max_age' => 0,
    'supports_credentials' => false,
];
