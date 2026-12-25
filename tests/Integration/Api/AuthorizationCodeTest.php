<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Exceptions\AuthenticationFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\RateLimited;
use UAMSWeb\Aether\Bynder\Api\Exceptions\ServerUnavailable;
use UAMSWeb\Aether\Bynder\Api\RefreshTokens;
use UAMSWeb\Aether\Bynder\Api\WaitLimit;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * The client on a portal set to the authorization-code grant
 * (UAMS-Web/aether-bynder#23): the sign-in URL, the code exchange, the
 * refresh from the stored sign-in, and what happens when Bynder refuses it.
 * Every request is faked.
 *
 * @command  vendor/bin/pest tests/Integration/Api/AuthorizationCodeTest.php
 */
beforeEach(function (): void {
    // Refuse any request a test does not fake, record waits, and hold tokens in a fresh array cache
    Http::preventStrayRequests();
    Sleep::fake();
    config()->set('cache.default', 'array');
    Cache::flush();

    // Configure an OAuth client on a fake portal, set to the authorization-code grant, with no retries
    config()->set('aether-bynder', [
        'domain' => 'portal.example.test',
        'client_id' => 'client-id-value',
        'client_secret' => 'client-secret-value',
        'permanent_token' => null,
        'container' => null,
        'grant' => 'authorization_code',
        'retries' => 0,
        'backoff_ms' => 100,
    ]);
});

/**
 * The fake token endpoint's URL.
 */
function bacTokenUrl(): string
{
    return 'https://portal.example.test/v6/authentication/oauth2/token';
}

/**
 * The requests sent so far whose URL contains a fragment.
 *
 * @param  string  $fragment  Part of the URL.
 * @return list<Request> The matching requests, in order.
 */
function bacRequests(string $fragment): array
{
    return array_values(Http::recorded(static fn (Request $request): bool => str_contains($request->url(), $fragment))
        ->map(static fn (array $pair): Request => $pair[0])
        ->all());
}

/**
 * The cache key of the access token refreshed from the sign-in.
 */
function bacTokenKey(): string
{
    return 'aether-bynder.access-token.'.hash('sha256', "https://portal.example.test\nclient-id-value").'.authorization-code';
}

/**
 * The name of the lock a refresh of the sign-in holds.
 */
function bacLockName(): string
{
    return 'aether-bynder.refresh.'.hash('sha256', "https://portal.example.test\nclient-id-value");
}

/**
 * A search answer with no assets.
 *
 * @return array<string, mixed> The answer's body.
 */
function bacNoMedia(): array
{
    return ['media' => [], 'total' => ['count' => 0]];
}

it('builds the sign-in URL with the client, the redirect URI, the scopes and the state', function (): void {
    // Build the URL
    $url = app(Client::class)->authorizationUrl('https://cms.example.test/cp/utilities/bynder/callback', 'state-value');

    // Expect the portal's authorization endpoint with each parameter, spaces encoded as %20
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect(strtok($url, '?'))->toBe('https://portal.example.test/v6/authentication/oauth2/auth')
        ->and($query)->toBe([
            'client_id' => 'client-id-value',
            'redirect_uri' => 'https://cms.example.test/cp/utilities/bynder/callback',
            'response_type' => 'code',
            'scope' => 'offline asset:read meta.assetbank:read',
            'state' => 'state-value',
        ])
        ->and($url)->toContain('scope='.rawurlencode('offline asset:read meta.assetbank:read').'&');
});

it('exchanges the code, stores the refresh token encrypted, and searches with the access token', function (): void {
    // Answer the exchange with both tokens, then the search
    Http::fake([
        bacTokenUrl() => Http::response(['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Complete the sign-in, then search
    $client = app(Client::class);
    $client->completeSignIn('code-value', 'https://cms.example.test/cp/utilities/bynder/callback');

    $page = $client->searchMedia();

    // Expect the exchange's fields, the refresh token stored, and the search sent with the access token
    $exchange = bacRequests('/oauth2/token')[0];
    expect($exchange->data())->toBe([
        'grant_type' => 'authorization_code',
        'code' => 'code-value',
        'redirect_uri' => 'https://cms.example.test/cp/utilities/bynder/callback',
        'client_id' => 'client-id-value',
        'client_secret' => 'client-secret-value',
    ])
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-1')
        ->and($client->signedIn())->toBeTrue()
        ->and($page->total)->toBe(0)
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-1'])
        ->and(bacRequests('/oauth2/token'))->toHaveCount(1);
});

it('keeps the refresh token in the cache only encrypted', function (): void {
    // Store a refresh token
    app(RefreshTokens::class)->put('refresh-plain-value');

    // Expect no cached value to carry it in the clear
    $key = 'aether-bynder.refresh-token.'.hash('sha256', "https://portal.example.test\nclient-id-value");
    $stored = Cache::get($key);
    expect($stored)->toBeString()
        ->and($stored)->not->toContain('refresh-plain-value')
        ->and(is_string($stored) ? decrypt($stored, false) : null)->toBe('refresh-plain-value');
});

it('reads no sign-in from a stored value that is not a string', function (): void {
    // Store a number where the token belongs
    $key = 'aether-bynder.refresh-token.'.hash('sha256', "https://portal.example.test\nclient-id-value");
    Cache::forever($key, 42);

    // Expect no sign-in
    expect(app(RefreshTokens::class)->get())->toBeNull();
});

it('reads no sign-in from an empty refresh token', function (): void {
    // Store an empty token, encrypted
    app(RefreshTokens::class)->put('');

    // Expect no sign-in
    expect(app(RefreshTokens::class)->get())->toBeNull()
        ->and(app(RefreshTokens::class)->has())->toBeFalse();
});

it('drops a stored refresh token it cannot decrypt', function (string $stored): void {
    // Store something the application key did not encrypt
    $key = 'aether-bynder.refresh-token.'.hash('sha256', "https://portal.example.test\nclient-id-value");
    Cache::forever($key, $stored);

    // Expect no sign-in, and the value gone
    expect(app(RefreshTokens::class)->get())->toBeNull()
        ->and(Cache::has($key))->toBeFalse();
})->with(['not encrypted' => ['not encrypted'], 'empty' => ['']]);

it('refuses the exchange when Bynder sends no refresh token, and stores nothing', function (array $answer, int $status, string $message): void {
    // Answer the exchange without both tokens, or refuse it
    Http::fake([bacTokenUrl() => Http::response($answer, $status)]);

    // Expect the typed error, and no sign-in kept
    $thrown = null;
    try {
        app(Client::class)->completeSignIn('code-value', 'https://cms.example.test/cp/utilities/bynder/callback');
    } catch (AuthenticationFailed $authenticationFailed) {
        $thrown = $authenticationFailed;
    }

    expect($thrown?->getMessage())->toBe($message)
        ->and($thrown?->getCode())->toBe($status === 200 ? 0 : $status)
        ->and($thrown?->getMessage())->not->toContain('code-value')
        ->and(app(RefreshTokens::class)->get())->toBeNull();
})->with([
    'an empty access token' => [['access_token' => '', 'refresh_token' => 'refresh-1'], 200, "Bynder's token endpoint answered the sign-in without an access token and a refresh token. Check BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET, the redirect URI registered for the portal's app, and that it may grant the offline scope."],
    'no refresh token' => [['access_token' => 'access-1', 'expires_in' => 3600], 200, "Bynder's token endpoint answered the sign-in without an access token and a refresh token. Check BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET, the redirect URI registered for the portal's app, and that it may grant the offline scope."],
    'no access token' => [['refresh_token' => 'refresh-1'], 200, "Bynder's token endpoint answered the sign-in without an access token and a refresh token. Check BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET, the redirect URI registered for the portal's app, and that it may grant the offline scope."],
    'an empty refresh token' => [['access_token' => 'access-1', 'refresh_token' => ''], 200, "Bynder's token endpoint answered the sign-in without an access token and a refresh token. Check BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET, the redirect URI registered for the portal's app, and that it may grant the offline scope."],
    'a refused code' => [['error' => 'invalid_grant'], 400, "Bynder's token endpoint refused the sign-in with HTTP 400. Check BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET, the redirect URI registered for the portal's app, and that it may grant the offline scope."],
]);

it('raises a rate-limit or a transient answer to the exchange as such', function (int $status, string $class, string $message): void {
    // Answer the exchange with a rate-limit or a server error
    Http::fake([bacTokenUrl() => Http::response([], $status)]);

    // Expect the typed error, and no sign-in kept
    $thrown = null;
    try {
        app(Client::class)->completeSignIn('code-value', 'https://cms.example.test/cp/utilities/bynder/callback');
    } catch (Throwable $throwable) {
        $thrown = $throwable;
    }

    expect($thrown instanceof Throwable ? $thrown::class : null)->toBe($class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and(app(RefreshTokens::class)->get())->toBeNull();
})->with([
    'rate-limited' => [429, RateLimited::class, 'Bynder rate-limited the request for v6/authentication/oauth2/token after 0 retries. Bynder pauses a client that exceeds its limit; try again in a few minutes.'],
    'unavailable' => [503, ServerUnavailable::class, 'Bynder was unavailable for v6/authentication/oauth2/token after 0 retries (last: HTTP 503).'],
]);

it('fails on missing settings before the exchange, and sends nothing', function (): void {
    // Leave out the client secret
    config()->set('aether-bynder.client_secret');
    Http::fake();

    // Complete the sign-in
    $thrown = null;
    try {
        app(Client::class)->completeSignIn('code-value', 'https://cms.example.test/cp/utilities/bynder/callback');
    } catch (MissingConfiguration $missingConfiguration) {
        $thrown = $missingConfiguration;
    }

    // Expect the missing variable named, and no request
    expect($thrown?->getMessage())->toContain('BYNDER_CLIENT_SECRET');
    Http::assertNothingSent();
});

it('raises a failed connection to the exchange as unavailable, without the code, and stores nothing', function (): void {
    // Fail the connection to the token endpoint
    Http::fake([bacTokenUrl() => Http::failedConnection()]);

    // Complete the sign-in
    $thrown = null;
    try {
        app(Client::class)->completeSignIn('code-value', 'https://cms.example.test/cp/utilities/bynder/callback');
    } catch (Throwable $throwable) {
        $thrown = $throwable;
    }

    // Expect the typed error with no code in it, and no sign-in kept
    expect($thrown instanceof Throwable ? $thrown::class : null)->toBe(ServerUnavailable::class)
        ->and($thrown?->getMessage())->toBe('Bynder was unavailable for v6/authentication/oauth2/token after 0 retries (last: no connection).')
        ->and($thrown?->getPrevious())->toBeNull()
        ->and(app(RefreshTokens::class)->get())->toBeNull();
});

it('retries a failed connection to the refresh, as any request', function (): void {
    // Store a sign-in, fail the first refresh's connection, then answer
    config()->set('aether-bynder.retries', 1);
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => Http::sequence()->pushFailedConnection()->push(['access_token' => 'access-1', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect the search sent with the token the second refresh returned
    expect(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-1']);
});

it('says nobody has signed in, and sends nothing, before a sign-in', function (): void {
    // Search with no stored sign-in
    Http::fake();
    $thrown = null;
    try {
        app(Client::class)->searchMedia();
    } catch (AuthenticationFailed $authenticationFailed) {
        $thrown = $authenticationFailed;
    }

    // Expect the error naming the utility, and no request
    expect($thrown?->getMessage())->toBe('Bynder is set to sign in with an authorization code, and nobody has signed in yet. Sign in from the Bynder utility.')
        ->and(app(Client::class)->signedIn())->toBeFalse();
    Http::assertNothingSent();
});

it('refreshes an access token from the stored sign-in and keeps a new refresh token', function (?string $newRefresh, string $kept): void {
    // Store a sign-in, and answer the refresh, then the search
    app(RefreshTokens::class)->put('refresh-1');
    $answer = ['access_token' => 'access-2', 'expires_in' => 3600];
    if ($newRefresh !== null) {
        $answer['refresh_token'] = $newRefresh;
    }

    Http::fake([
        bacTokenUrl() => Http::response($answer),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search twice
    app(Client::class)->searchMedia();
    app(Client::class)->searchMedia();

    // Expect one refresh with its fields, the access token reused, and the refresh token Bynder sent kept
    expect(bacRequests('/oauth2/token'))->toHaveCount(1)
        ->and(bacRequests('/oauth2/token')[0]->data())->toBe([
            'grant_type' => 'refresh_token',
            'refresh_token' => 'refresh-1',
            'client_id' => 'client-id-value',
            'client_secret' => 'client-secret-value',
        ])
        ->and(bacRequests('/api/v4/media/')[1]->header('Authorization'))->toBe(['Bearer access-2'])
        ->and(app(RefreshTokens::class)->get())->toBe($kept);
})->with([
    'a new refresh token' => ['refresh-2', 'refresh-2'],
    'none sent' => [null, 'refresh-1'],
    'an empty one' => ['', 'refresh-1'],
]);

it('drops a sign-in the token endpoint refuses and asks for a new one', function (int $status): void {
    // Store a sign-in, and refuse the refresh
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([bacTokenUrl() => Http::response(['error' => 'invalid_grant'], $status)]);

    // Search
    $thrown = null;
    try {
        app(Client::class)->searchMedia();
    } catch (AuthenticationFailed $authenticationFailed) {
        $thrown = $authenticationFailed;
    }

    // Expect the error asking for a new sign-in, without the token, and the sign-in gone
    expect($thrown?->getMessage())->toBe("Bynder's token endpoint refused the stored sign-in with HTTP {$status}. Sign in again from the Bynder utility.")
        ->and($thrown?->getMessage())->not->toContain('refresh-1')
        ->and(app(RefreshTokens::class)->get())->toBeNull();
})->with([400, 401]);

it('keeps a newer sign-in another request stored while this refresh was refused, and uses it', function (): void {
    // Store a sign-in, and have the first refresh refused after another request has stored a newer one
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => function (Request $request) {
            // The first refresh races a concurrent one that rotated the token
            if (($request->data()['refresh_token'] ?? null) === 'refresh-1') {
                app(RefreshTokens::class)->put('refresh-2');

                return Http::response(['error' => 'invalid_grant'], 400);
            }

            return Http::response(['access_token' => 'access-2', 'expires_in' => 3600]);
        },
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect a second refresh with the newer token, its access token used, and the newer sign-in kept
    $refreshes = bacRequests('/oauth2/token');
    expect($refreshes)->toHaveCount(2)
        ->and($refreshes[1]->data()['refresh_token'] ?? null)->toBe('refresh-2')
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-2'])
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-2');
});

it('uses the access token a concurrent refresh cached rather than refreshing again', function (): void {
    // Store a sign-in, and have the refresh refused after another request stored a newer one and cached its access token
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => function () {
            app(RefreshTokens::class)->put('refresh-2');
            Cache::put('aether-bynder.access-token.'.hash('sha256', "https://portal.example.test\nclient-id-value").'.authorization-code', 'access-other', 600);

            return Http::response(['error' => 'invalid_grant'], 400);
        },
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect one refresh, the other request's access token used, and the newer sign-in kept
    expect(bacRequests('/oauth2/token'))->toHaveCount(1)
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-other'])
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-2');
});

it('refreshes with the newer sign-in when the access token a concurrent refresh cached is empty', function (): void {
    // Store a sign-in, and have the refresh refused after another request stored a newer one and an empty access token
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => function (Request $request) {
            if (($request->data()['refresh_token'] ?? null) === 'refresh-1') {
                app(RefreshTokens::class)->put('refresh-2');
                Cache::put('aether-bynder.access-token.'.hash('sha256', "https://portal.example.test\nclient-id-value").'.authorization-code', '', 600);

                return Http::response(['error' => 'invalid_grant'], 400);
            }

            return Http::response(['access_token' => 'access-2', 'expires_in' => 3600]);
        },
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect a second refresh, and its access token used
    expect(bacRequests('/oauth2/token'))->toHaveCount(2)
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-2']);
});

it('refreshes again a minute before the access token expires', function (int $elapsed, int $refreshes): void {
    // Store a sign-in, and answer every refresh and search
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => Http::response(['access_token' => 'access-1', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search, wait, and search again
    app(Client::class)->searchMedia();
    test()->travel($elapsed)->seconds();
    app(Client::class)->searchMedia();

    // Expect a second refresh only once the token is within a minute of expiring
    expect(bacRequests('/oauth2/token'))->toHaveCount($refreshes);
})->with([
    'well before' => [3539, 1],
    'within the minute' => [3541, 2],
]);

it('asks for a new sign-in when the refresh is refused after another request dropped the sign-in', function (): void {
    // Store a sign-in, and have the refresh refused after another request dropped it
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => function () {
            app(RefreshTokens::class)->forget();

            return Http::response(['error' => 'invalid_grant'], 401);
        },
    ]);

    // Search
    $thrown = null;
    try {
        app(Client::class)->searchMedia();
    } catch (AuthenticationFailed $authenticationFailed) {
        $thrown = $authenticationFailed;
    }

    // Expect one refresh, the error asking for a new sign-in, and still no sign-in
    expect(bacRequests('/oauth2/token'))->toHaveCount(1)
        ->and($thrown?->getMessage())->toBe("Bynder's token endpoint refused the stored sign-in with HTTP 401. Sign in again from the Bynder utility.")
        ->and(app(RefreshTokens::class)->get())->toBeNull();
});

it('tries a newer sign-in only once, and leaves one it did not send', function (): void {
    // Store a sign-in, and have every refresh refused while another request keeps storing newer ones
    app(RefreshTokens::class)->put('refresh-1');
    $issued = 1;
    Http::fake([
        bacTokenUrl() => function () use (&$issued) {
            $issued++;
            app(RefreshTokens::class)->put("refresh-{$issued}");

            return Http::response(['error' => 'invalid_grant'], 400);
        },
    ]);

    // Search
    $thrown = null;
    try {
        app(Client::class)->searchMedia();
    } catch (AuthenticationFailed $authenticationFailed) {
        $thrown = $authenticationFailed;
    }

    // Expect two refreshes, the error, and the newest sign-in left for the request that stored it
    expect(bacRequests('/oauth2/token'))->toHaveCount(2)
        ->and($thrown?->getMessage())->toBe("Bynder's token endpoint refused the stored sign-in with HTTP 400. Sign in again from the Bynder utility.")
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-3');
});

it('waits for a refresh under way and uses the access token it cached, sending no refresh of its own', function (): void {
    // Store a sign-in, and hold the refresh lock as another request does mid-refresh
    app(RefreshTokens::class)->put('refresh-1');
    $other = Cache::lock(bacLockName(), 30);
    expect($other->get())->toBeTrue();

    // The other request finishes while this one waits: it stores the rotated sign-in and its access token
    Sleep::whenFakingSleep(function () use ($other): void {
        if (Cache::get(bacTokenKey()) === null) {
            app(RefreshTokens::class)->put('refresh-2');
            Cache::put(bacTokenKey(), 'access-other', 600);
            $other->release();
        }
    });
    Http::fake([
        bacTokenUrl() => Http::response(['error' => 'invalid_grant'], 400),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect no refresh sent, the other request's access token used, and its sign-in kept
    expect(bacRequests('/oauth2/token'))->toBe([])
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-other'])
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-2');
});

it('refreshes with the sign-in a refresh under way stored when the access token it cached is empty', function (): void {
    // Store a sign-in, and hold the refresh lock as another request does mid-refresh
    app(RefreshTokens::class)->put('refresh-1');
    $other = Cache::lock(bacLockName(), 30);
    expect($other->get())->toBeTrue();

    // The other request stores the rotated sign-in but caches an empty access token, then lets go
    Sleep::whenFakingSleep(function () use ($other): void {
        app(RefreshTokens::class)->put('refresh-2');
        Cache::put(bacTokenKey(), '', 600);
        $other->release();
    });
    Http::fake([
        bacTokenUrl() => fn (Request $request) => ($request->data()['refresh_token'] ?? null) === 'refresh-2'
            ? Http::response(['access_token' => 'access-2', 'expires_in' => 3600])
            : Http::response(['error' => 'invalid_grant'], 400),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect one refresh, with the rotated sign-in, and that sign-in kept
    $refreshes = bacRequests('/oauth2/token');
    expect($refreshes)->toHaveCount(1)
        ->and($refreshes[0]->data()['refresh_token'] ?? null)->toBe('refresh-2')
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-2'])
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-2');
});

it('holds the refresh lock while it refreshes, for at most 90 seconds', function (): void {
    // Store a sign-in, and look at the lock while the refresh is sent
    app(RefreshTokens::class)->put('refresh-1');
    $held = [];
    Http::fake([
        bacTokenUrl() => function () use (&$held) {
            // Taken now, and lapsed only once its 90 seconds are up
            $held[] = Cache::lock(bacLockName(), 1)->get();
            test()->travel(89)->seconds();
            $held[] = Cache::lock(bacLockName(), 1)->get();
            test()->travel(1)->seconds();
            $probe = Cache::lock(bacLockName(), 1);
            $held[] = $probe->get();
            $probe->release();

            return Http::response(['access_token' => 'access-2', 'expires_in' => 3600]);
        },
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect the lock held through the refresh until it lapsed
    expect($held)->toBe([false, false, true]);
});

it('lets go of the refresh lock once the refresh is done', function (int $status, array $answer): void {
    // Store a sign-in, and answer the refresh
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => Http::response($answer, $status),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search, which succeeds or asks for a new sign-in
    try {
        app(Client::class)->searchMedia();
    } catch (AuthenticationFailed) {
        // The refused refresh
    }

    // Expect the lock free at once
    expect(Cache::lock(bacLockName(), 1)->get())->toBeTrue();
})->with([
    'a refresh that succeeds' => [200, ['access_token' => 'access-2', 'expires_in' => 3600]],
    'a refused refresh' => [400, ['error' => 'invalid_grant']],
]);

it('keeps an access token another request cached while Bynder refused the one this request sent', function (): void {
    // Store a sign-in and a cached access token that Bynder will refuse
    app(RefreshTokens::class)->put('refresh-1');
    Cache::put(bacTokenKey(), 'access-1', 600);
    Http::fake([
        bacTokenUrl() => Http::response(['access_token' => 'access-3', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => function (Request $request) {
            // The first search is refused after another request has refreshed and cached a newer token
            if ($request->header('Authorization') === ['Bearer access-1']) {
                Cache::put(bacTokenKey(), 'access-2', 600);

                return Http::response(['error' => 'expired'], 401);
            }

            return Http::response(bacNoMedia());
        },
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect no refresh, and the search sent again with the newer token, which stays cached
    expect(bacRequests('/oauth2/token'))->toBe([])
        ->and(bacRequests('/api/v4/media/')[1]->header('Authorization'))->toBe(['Bearer access-2'])
        ->and(Cache::get(bacTokenKey()))->toBe('access-2');
});

it('gives up after waiting 10 seconds for a refresh that holds the lock, and keeps the sign-in', function (): void {
    // Store a sign-in, hold the refresh lock for good, and let waits move the clock
    app(RefreshTokens::class)->put('refresh-1');
    expect(Cache::lock(bacLockName(), 300)->get())->toBeTrue();
    Sleep::fake(syncWithCarbon: true);
    Http::fake();
    $start = now();

    // Search
    $thrown = null;
    try {
        app(Client::class)->searchMedia();
    } catch (ServerUnavailable $serverUnavailable) {
        $thrown = $serverUnavailable;
    }

    // Expect the busy error after about 10 seconds, no refresh sent, and the sign-in kept
    $waited = $start->diffInMilliseconds(now());
    expect($thrown?->getMessage())->toBe('Another request was still refreshing the Bynder sign-in after 10 seconds.')
        ->and($waited)->toBeGreaterThanOrEqual(9500.0)->toBeLessThanOrEqual(10000.0)
        ->and(bacRequests('/oauth2/token'))->toBe([])
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-1');
});

it('refreshes without a lock on a cache store that offers none', function (): void {
    // A cache store that holds values but offers no locks
    $store = new class implements Store
    {
        private ArrayStore $values;

        public function __construct()
        {
            $this->values = new ArrayStore;
        }

        public function get($key): mixed
        {
            return $this->values->get($key);
        }

        /**
         * @param  array<mixed>  $keys
         * @return array<mixed>
         */
        public function many(array $keys): array
        {
            return $this->values->many($keys);
        }

        public function put($key, $value, $seconds): bool
        {
            return $this->values->put($key, $value, $seconds);
        }

        /**
         * @param  array<mixed>  $values
         */
        public function putMany(array $values, $seconds): bool
        {
            return $this->values->putMany($values, $seconds);
        }

        public function increment($key, $value = 1): int
        {
            return $this->values->increment($key, $value);
        }

        public function decrement($key, $value = 1): int
        {
            return $this->values->decrement($key, $value);
        }

        public function forever($key, $value): bool
        {
            return $this->values->forever($key, $value);
        }

        public function touch($key, $seconds): bool
        {
            return $this->values->touch($key, $seconds);
        }

        public function forget($key): bool
        {
            return $this->values->forget($key);
        }

        public function flush(): bool
        {
            return $this->values->flush();
        }

        public function getPrefix(): string
        {
            return '';
        }
    };
    $cache = new Repository($store);
    $configuration = Configuration::fromConfig();
    $tokens = new RefreshTokens($cache, $configuration);
    $tokens->put('refresh-1');
    Http::fake([
        bacTokenUrl() => Http::response(['access_token' => 'access-2', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search through a client on that store
    new Client($configuration, app(HttpFactory::class), $cache, app(WaitLimit::class), $tokens)->searchMedia();

    // Expect the refresh made and its access token used
    expect(bacRequests('/oauth2/token'))->toHaveCount(1)
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-2']);
});

it('keeps the sign-in when the refresh fails for another reason', function (int $status, ?array $answer, string $class): void {
    // Store a sign-in, and answer the refresh with a failure that is not a refusal of it
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([bacTokenUrl() => Http::response($answer ?? [], $status)]);

    // Search
    $thrown = null;
    try {
        app(Client::class)->searchMedia();
    } catch (Throwable $throwable) {
        $thrown = $throwable;
    }

    // Expect the typed error, and the sign-in kept for a later try
    expect($thrown instanceof Throwable ? $thrown::class : null)->toBe($class)
        ->and(app(RefreshTokens::class)->get())->toBe('refresh-1');
})->with([
    'rate-limited' => [429, null, RateLimited::class],
    'unavailable' => [503, null, ServerUnavailable::class],
    'forbidden' => [403, null, AuthenticationFailed::class],
    'no access token' => [200, ['token_type' => 'bearer'], AuthenticationFailed::class],
    'an empty access token' => [200, ['access_token' => ''], AuthenticationFailed::class],
]);

it('refreshes once when Bynder refuses the access token, and names the sign-in when it refuses again', function (): void {
    // Store a sign-in, and refuse every search
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake([
        bacTokenUrl() => Http::sequence()->push(['access_token' => 'access-1', 'expires_in' => 3600])->push(['access_token' => 'access-2', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => Http::response([], 401),
    ]);

    // Search
    $thrown = null;
    try {
        app(Client::class)->searchMedia();
    } catch (AuthenticationFailed $authenticationFailed) {
        $thrown = $authenticationFailed;
    }

    // Expect two refreshes, two searches, and the error pointing at the sign-in
    expect(bacRequests('/oauth2/token'))->toHaveCount(2)
        ->and(bacRequests('/api/v4/media/'))->toHaveCount(2)
        ->and($thrown?->getMessage())->toBe('Bynder refused the request for api/v4/media/ with HTTP 401. Check the Bynder sign-in in the Bynder utility and the scopes the portal grants them.');
});

it('caches the access token apart from a client-credentials token', function (): void {
    // Store a sign-in, and cache a client-credentials token under its key
    app(RefreshTokens::class)->put('refresh-1');
    Cache::put('aether-bynder.access-token.'.hash('sha256', "https://portal.example.test\nclient-id-value"), 'client-credentials-token', 600);
    Http::fake([
        bacTokenUrl() => Http::response(['access_token' => 'access-1', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => Http::response(bacNoMedia()),
    ]);

    // Search
    app(Client::class)->searchMedia();

    // Expect the sign-in's token used, and cached under its own key
    expect(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer access-1'])
        ->and(Cache::get('aether-bynder.access-token.'.hash('sha256', "https://portal.example.test\nclient-id-value").'.authorization-code'))->toBe('access-1');
});

it('uses the permanent token over the sign-in when one is set', function (): void {
    // Set a permanent token beside the grant, and store a sign-in
    config()->set('aether-bynder.permanent_token', 'permanent-token-value');
    app(RefreshTokens::class)->put('refresh-1');
    Http::fake(['portal.example.test/api/v4/media/*' => Http::response(bacNoMedia())]);

    // Search
    app(Client::class)->searchMedia();

    // Expect no token request and the permanent token sent
    expect(bacRequests('/oauth2/token'))->toHaveCount(0)
        ->and(bacRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer permanent-token-value']);
});

it('logs nothing that carries a code or a token through the sign-in and the refresh', function (): void {
    // Record every log line, and answer an exchange, a refused search, a refresh and a search
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message;
    });
    config()->set('aether-bynder.retries', 1);
    Http::fake([
        bacTokenUrl() => Http::sequence()
            ->push(['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600])
            ->push(['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600]),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 503)->push([], 401)->push(bacNoMedia()),
    ]);

    // Sign in, and search through a retry and a refresh
    $client = app(Client::class);
    $client->completeSignIn('code-value', 'https://cms.example.test/cp/utilities/bynder/callback');
    $client->searchMedia();

    // Expect log lines, and none with a code, a token or the secret
    $logged = implode("\n", $lines);
    expect($lines)->not->toBeEmpty();
    foreach (['code-value', 'access-1', 'access-2', 'refresh-1', 'refresh-2', 'client-secret-value'] as $secret) {
        expect($logged)->not->toContain($secret);
    }
});

it('reads the grant from the settings, in any case, and only without a permanent token', function (array $settings, bool $authorizationCode): void {
    // Read the settings
    $configuration = new Configuration($settings);

    // Expect the authorization-code grant only where it is named and no permanent token is set
    expect($configuration->usesAuthorizationCode())->toBe($authorizationCode);
})->with([
    'named' => [['grant' => 'authorization_code'], true],
    'named in capitals, with spaces' => [['grant' => '  AUTHORIZATION_CODE '], true],
    'client credentials' => [['grant' => 'client_credentials'], false],
    'not set' => [[], false],
    'something else' => [['grant' => 'password'], false],
    'beside a permanent token' => [['grant' => 'authorization_code', 'permanent_token' => 'token'], false],
]);
