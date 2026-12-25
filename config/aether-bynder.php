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
| Every setting is read from an environment variable. The portal address and
| the credentials default to null, so they never live in a repository; the
| two retry settings default to numbers.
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

    // The folder in that container an imported asset is saved in, such as
    // `bynder`. Optional: without it, assets are saved at the container's root.
    'folder' => env('BYNDER_FOLDER'),

    // The Bynder derivative to import in place of the original file, named as
    // Bynder names its thumbnails, such as `webimage`. Optional: without it,
    // the original file is imported.
    'derivative' => env('BYNDER_DERIVATIVE'),

    // The shared secret a Bynder change notice carries, in the
    // `X-Bynder-Webhook-Secret` header or the `secret` query parameter of the
    // webhook URL. Optional: without it the webhook refuses every notice.
    'webhook_secret' => env('BYNDER_WEBHOOK_SECRET'),

    // How the OAuth client signs in when no permanent token is set:
    // `client_credentials` (the default) or `authorization_code`, for a portal
    // that allows only the authorization-code grant. With
    // `authorization_code`, a person signs in to Bynder from the Bynder
    // utility, and the refresh token is kept encrypted in the cache store.
    'grant' => env('BYNDER_GRANT', 'client_credentials'),

    // How many times a request is retried after a rate-limit (HTTP 429) or a
    // transient server answer (HTTP 500, 502, 503 or 504, or no connection)
    // before the client gives up. A whole number, 0 or more.
    'retries' => env('BYNDER_RETRIES', 3),

    // When the scheduler runs `aether-bynder:sync`, as a cron expression;
    // hourly unless set. Set it empty to leave the sync to the webhook and to
    // runs by hand.
    'sync_schedule' => env('BYNDER_SYNC_SCHEDULE', '0 * * * *'),

    // The first wait before a retry, in milliseconds. It doubles on each
    // further retry; a `Retry-After` header from Bynder takes its place. In a
    // web request no single wait exceeds 30 seconds: a doubling wait is cut
    // to it, and a longer `Retry-After` gives up at once. A console or queued
    // run waits as long as Bynder asks.
    'backoff_ms' => env('BYNDER_BACKOFF_MS', 1000),

    // Which Bynder value fills which asset field when an asset is imported:
    // field handles of the container's asset blueprint, each mapped to a
    // source. A source is `name`, `description`, `copyright`, `tags`, or
    // `property:<name>` for a metaproperty, named as
    // `php artisan aether-bynder:metaproperties` lists them. A field the
    // blueprint lacks is skipped, and a value an editor has entered is kept.
    'mapping' => [
        'title' => 'name',
        'caption' => 'description',
    ],

    // A container's own mapping, laid over `mapping` field by field and keyed
    // by the container's handle. Map a field to null to drop a default. For
    // example, for images whose photographer is a metaproperty:
    // 'images' => ['creator' => 'property:photographer', 'title' => null],
    'container_mappings' => [],

];
