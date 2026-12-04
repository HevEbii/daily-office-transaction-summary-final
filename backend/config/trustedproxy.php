<?php

/*
| Week 16 (R-13): the addresses allowed to set X-Forwarded-* headers. Laravel's TrustProxies
| middleware reads this at request time, so it also works with a cached configuration (where
| env() is no longer available to bootstrap/app.php).
|
| Development: 127.0.0.1, because the Apache TLS proxy forwards to `php artisan serve`.
| Production-like (PHP inside Apache, no proxy): empty. There, the client's own address is
| 127.0.0.1 on this laptop, so trusting it would let any local client forge its address
| (and escape the per-client sign-in limit) or claim HTTPS.
*/
return [
    'proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('DOTS_TRUSTED_PROXIES', '127.0.0.1'))))),
];
