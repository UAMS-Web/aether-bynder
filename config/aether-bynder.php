<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Add-on configuration
|--------------------------------------------------------------------------
|
| Statamic merges this file into the application's config under the add-on's
| handle (the package name without its vendor: `aether-bynder`), so
| `config('aether-bynder.domain')` reads it. The host publishes it to its own
| `config/` directory with:
|
|     php artisan vendor:publish --tag=aether-bynder-config
|
| Every setting is read from an environment variable, and every default is
| null: the portal address and the credentials never live in a repository.
| The add-on boots with none of them set; the Bynder utility in the Control
| Panel then reports the connection as not configured.
|
*/

return [

    // The Bynder portal's host name, such as `example.bynder.com`.
    'domain' => env('BYNDER_DOMAIN'),

    // The OAuth 2.0 client id and secret of the portal's app registration.
    // Both are needed unless a permanent token is set.
    'client_id' => env('BYNDER_CLIENT_ID'),
    'client_secret' => env('BYNDER_CLIENT_SECRET'),

    // A permanent token, used in place of the client id and secret. Optional.
    'permanent_token' => env('BYNDER_PERMANENT_TOKEN'),

    // The handle of the Statamic asset container the add-on uses by default.
    // Optional: the connection is configured without it.
    'container' => env('BYNDER_CONTAINER'),

];
