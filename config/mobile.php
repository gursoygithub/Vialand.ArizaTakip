<?php

/*
 * Mobile app API (/api/v1). The app signs in at GYS (gys-mobile-auth) and
 * sends that token; it carries the TC kimlik no encrypted in "reqId".
 * Secrets live only in the server's .env.
 */
return [

    'enabled' => (bool) env('MOBILE_API_ENABLED', false),

    // Decrypts reqId: AES-256-GCM, key = first 32 hex chars of SHA-256 of it.
    'payload_secret' => env('MOBILE_PAYLOAD_SECRET'),

    // HS256 signing key of the token. Empty: the derived 32-character key
    // above, which is what GYS signs with.
    'jwt_secret' => env('MOBILE_JWT_SECRET'),

    'issuer' => env('MOBILE_JWT_ISSUER', 'gys-mobile-auth'),

    'audience' => env('MOBILE_JWT_AUDIENCE', 'gys-hr-api'),

    // Clock difference tolerated between GYS and us, in seconds.
    'leeway' => (int) env('MOBILE_JWT_LEEWAY', 60),

    // Requests per minute per person.
    'rate_limit' => (int) env('MOBILE_API_RATE_LIMIT', 120),

];
