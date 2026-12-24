<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Exceptions\RateLimited;
use UAMSWeb\Aether\Bynder\Api\Exceptions\ServerUnavailable;
use UAMSWeb\Aether\Bynder\Api\WaitLimit;

// The client's test helpers, declared once whichever of its test files a worker loads first
require_once __DIR__.'/helpers.php';

/**
 * The API client retries a rate-limit, a transient answer or a failed
 * connection with a doubling wait or the wait Bynder asks for, bounded in a
 * web request, and types the answers it gives up on. Split from
 * `ClientTest.php` so neither class dominates a parallel run. Every request
 * is faked: a request no fake answers fails the test.
 *
 * @command  vendor/bin/pest tests/Integration/Api/ClientRetryTest.php
 */
beforeEach(function (): void {
    // Refuse any request a test does not fake, and record waits instead of sleeping
    Http::preventStrayRequests();
    Sleep::fake();

    // Hold tokens in a fresh array cache
    config()->set('cache.default', 'array');
    Cache::flush();

    // Configure an OAuth client on a fake portal, with short, countable waits
    config()->set('aether-bynder', [
        'domain' => 'portal.example.test',
        'client_id' => 'client-id-value',
        'client_secret' => 'client-secret-value',
        'permanent_token' => null,
        'container' => null,
        'retries' => 3,
        'backoff_ms' => 100,
    ]);
});

it('retries a rate-limit with a doubling wait and then succeeds', function (): void {
    // Rate-limit twice, then answer
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429)->push([], 429)->push(bynderFixture('media')),
    ]);

    // Fetch
    $media = app(Client::class)->media('A1B2');

    // Expect the asset after two waits of 100 and 200 ms
    expect($media)->toEqual(bynderFixtureMedia())
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(3);
    Sleep::assertSequence([Sleep::for(100)->milliseconds(), Sleep::for(200)->milliseconds()]);
});

it('waits as long as Bynder asks in Retry-After', function (string $retryAfter, int $milliseconds): void {
    // Rate-limit once with a Retry-After in whole seconds
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429, ['Retry-After' => $retryAfter])->push(bynderFixture('media')),
    ]);

    // Fetch
    app(Client::class)->media('A1B2');

    // Expect one wait of that many seconds
    Sleep::assertSequence([Sleep::for($milliseconds)->milliseconds()]);
})->with([
    'seven seconds' => ['7', 7000],
    'no wait' => ['0', 0],
]);

it('waits up to 30 seconds in a web request', function (string $retryAfter, int $milliseconds): void {
    // Limit the waits as a web request does, and rate-limit once
    app()->instance(WaitLimit::class, WaitLimit::webRequest());
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429, ['Retry-After' => $retryAfter])->push(bynderFixture('media')),
    ]);

    // Fetch
    $media = app(Client::class)->media('A1B2');

    // Expect the asset after the full wait Bynder asked for
    expect($media)->toEqual(bynderFixtureMedia());
    Sleep::assertSequence([Sleep::for($milliseconds)->milliseconds()]);
})->with([
    'seven seconds' => ['7', 7000],
    'exactly the limit' => ['30', 30_000],
]);

it('gives up at once in a web request when Bynder asks for a longer wait', function (int $status, string $class, string $message): void {
    // Limit the waits as a web request does, and ask for 31 seconds
    app()->instance(WaitLimit::class, WaitLimit::webRequest());
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], $status, ['Retry-After' => '31']),
    ]);

    // Expect the typed error after one request and no wait
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown instanceof Throwable ? $thrown::class : null)->toBe($class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and($thrown?->getCode())->toBe($status)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(1);
    Sleep::assertNeverSlept();
})->with([
    'a rate-limit' => [429, RateLimited::class, 'Bynder rate-limited the request for api/v4/media/A1B2/ and asked for a wait of 31 seconds, longer than the 30 seconds a web request waits; try again in a few minutes.'],
    'a transient answer' => [503, ServerUnavailable::class, 'Bynder was unavailable for api/v4/media/A1B2/ (HTTP 503) and asked for a wait of 31 seconds, longer than the 30 seconds a web request waits.'],
]);

it('gives up at once on a Retry-After too large to count in microseconds', function (): void {
    // Limit the waits as a web request does, and ask for more seconds than fit in milliseconds
    app()->instance(WaitLimit::class, WaitLimit::webRequest());
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], 429, ['Retry-After' => '10000000000000000']),
    ]);

    // Expect the rate-limit error, not a type error, and no wait
    expect(bynderThrown(fn () => app(Client::class)->media('A1B2')))->toBeInstanceOf(RateLimited::class);
    Sleep::assertNeverSlept();
});

it('waits the longest wait Sleep can count in a console run when Bynder asks for more', function (): void {
    // Ask for more seconds than fit in milliseconds, with the binding a console run gets
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429, ['Retry-After' => '10000000000000000'])->push(bynderFixture('media')),
    ]);

    // Fetch
    app(Client::class)->media('A1B2');

    // Expect one wait of the most whole seconds that still count in microseconds, which PHP 8.5 requires of Sleep
    Sleep::assertSequence([Sleep::for(intdiv(PHP_INT_MAX, 1_000_000) * 1000)->milliseconds()]);
});

it('waits as long as Bynder asks in a console or queued run', function (): void {
    // Ask for Bynder's five-minute pause, with the binding a console run gets
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429, ['Retry-After' => '300'])->push(bynderFixture('media')),
    ]);

    // Fetch
    $media = app(Client::class)->media('A1B2');

    // Expect the asset after the full five minutes
    expect(app()->runningInConsole())->toBeTrue()
        ->and($media)->toEqual(bynderFixtureMedia());
    Sleep::assertSequence([Sleep::for(300_000)->milliseconds()]);
});

it('cuts a doubling wait to the limit in a web request, and not in a console run', function (bool $web, int $first, int $second): void {
    // Start the doubling at 20 seconds, and rate-limit twice without a Retry-After
    config()->set('aether-bynder.backoff_ms', 20_000);
    if ($web) {
        app()->instance(WaitLimit::class, WaitLimit::webRequest());
    }

    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429)->push([], 429)->push(bynderFixture('media')),
    ]);

    // Fetch
    app(Client::class)->media('A1B2');

    // Expect the second wait cut to 30 seconds only in the web request
    Sleep::assertSequence([Sleep::for($first)->milliseconds(), Sleep::for($second)->milliseconds()]);
})->with([
    'a web request' => [true, 20_000, 30_000],
    'a console run' => [false, 20_000, 40_000],
]);

it('binds the limit by whether the process is a web request', function (bool $runningInConsole, ?int $seconds): void {
    // Make the application report the kind of process
    $property = new ReflectionProperty(app(), 'isRunningInConsole');
    $property->setValue(app(), $runningInConsole);

    // Expect the bound limit to follow it
    expect(app(WaitLimit::class)->seconds)->toBe($seconds);
})->with([
    'a web request' => [false, 30],
    'a console or queued run' => [true, null],
]);

it('ignores a Retry-After that is not a number of seconds', function (string $retryAfter): void {
    // Rate-limit once with an unusable Retry-After
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429, ['Retry-After' => $retryAfter])->push(bynderFixture('media')),
    ]);

    // Fetch
    app(Client::class)->media('A1B2');

    // Expect the configured wait
    Sleep::assertSequence([Sleep::for(100)->milliseconds()]);
})->with([
    'a date' => ['Wed, 21 Oct 2026 07:28:00 GMT'],
    'a negative number' => ['-1'],
    'a fraction' => ['1.5'],
]);

it('raises a rate-limit error once the retries are spent', function (): void {
    // Allow two retries, and rate-limit every request
    config()->set('aether-bynder.retries', 2);
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], 429),
    ]);

    // Expect the typed error after three requests and two waits
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(RateLimited::class)
        ->and($thrown?->getMessage())->toBe('Bynder rate-limited the request for api/v4/media/A1B2/ after 2 retries. Bynder pauses a client that exceeds its limit; try again in a few minutes.')
        ->and($thrown?->getCode())->toBe(429)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(3);
    Sleep::assertSequence([Sleep::for(100)->milliseconds(), Sleep::for(200)->milliseconds()]);
});

it('does not retry when no retries are configured', function (): void {
    // Allow no retries, and rate-limit the request
    config()->set('aether-bynder.retries', 0);
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], 429),
    ]);

    // Expect the typed error at once
    expect(bynderThrown(fn () => app(Client::class)->media('A1B2')))->toBeInstanceOf(RateLimited::class)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('retries a transient server answer and then raises an unavailable error', function (int $status): void {
    // Allow one retry, and fail every request with the status
    config()->set('aether-bynder.retries', 1);
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], $status),
    ]);

    // Expect the typed error after two requests and one wait
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(ServerUnavailable::class)
        ->and($thrown?->getMessage())->toBe("Bynder was unavailable for api/v4/media/A1B2/ after 1 retries (last: HTTP {$status}).")
        ->and($thrown?->getCode())->toBe($status)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(2);
    Sleep::assertSequence([Sleep::for(100)->milliseconds()]);
})->with([500, 502, 503, 504]);

it('retries a failed connection and then raises an unavailable error', function (): void {
    // Allow one retry, and fail every connection
    config()->set('aether-bynder.retries', 1);
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => static fn (): never => throw new ConnectionException('Could not resolve host'),
    ]);

    // Expect the typed error after one wait
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(ServerUnavailable::class)
        ->and($thrown?->getMessage())->toBe('Bynder was unavailable for api/v4/media/A1B2/ after 1 retries (last: no connection).')
        ->and($thrown?->getCode())->toBe(0);
    Sleep::assertSequence([Sleep::for(100)->milliseconds()]);
});

it('recovers from a failed connection when a retry connects', function (): void {
    // Fail the first connection, then answer
    $calls = 0;
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => static function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw new ConnectionException('Could not resolve host');
            }

            return Http::response(bynderFixture('media'));
        },
    ]);

    // Expect the asset after one wait
    expect(app(Client::class)->media('A1B2'))->toEqual(bynderFixtureMedia());
    Sleep::assertSequence([Sleep::for(100)->milliseconds()]);
});

it('types a rate-limit or a transient answer from the token endpoint', function (int $status, string $class, string $message): void {
    // Answer the token request with a rate-limit or a server error
    Http::fake([
        bynderTokenUrl() => Http::response([], $status),
    ]);

    // Expect the typed error, and no API request
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown instanceof Throwable ? $thrown::class : null)->toBe($class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and(bynderRequests('/api/v4/'))->toHaveCount(0);
})->with([
    'rate-limited' => [429, RateLimited::class, 'Bynder rate-limited the request for v6/authentication/oauth2/token after 0 retries. Bynder pauses a client that exceeds its limit; try again in a few minutes.'],
    'unavailable' => [503, ServerUnavailable::class, 'Bynder was unavailable for v6/authentication/oauth2/token after 0 retries (last: HTTP 503).'],
    'a bad gateway' => [502, ServerUnavailable::class, 'Bynder was unavailable for v6/authentication/oauth2/token after 0 retries (last: HTTP 502).'],
]);
