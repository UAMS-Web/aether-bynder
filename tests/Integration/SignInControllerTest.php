<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Auth\File\User as FileUser;
use UAMSWeb\Aether\Bynder\Api\RefreshTokens;
use UAMSWeb\Aether\Bynder\Http\Controllers\SignInController;

/**
 * The Bynder utility's authorization-code sign-in (UAMS-Web/aether-bynder#23):
 * the start sends the person to Bynder with a state kept in the session, the
 * callback stores the sign-in only when that state comes back, and the utility
 * reports whether someone has signed in without showing a code or a token.
 * Every request is faked.
 *
 * @command  vendor/bin/pest tests/Integration/SignInControllerTest.php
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
 * A Control Panel user, super or without any permission.
 *
 * @param  bool  $super  Whether the user is a super user.
 * @return FileUser The user.
 */
function bsiUser(bool $super = true): FileUser
{
    // Build the user one call at a time, since the fluent setters return mixed
    $user = new FileUser;
    $user->id($super ? 'bynder-admin' : 'bynder-editor');
    $user->email($super ? 'admin@example.test' : 'editor@example.test');
    if ($super) {
        $user->makeSuper();
    }

    return $user;
}

/**
 * A Control Panel route's URL.
 *
 * @param  string  $name  The route's name.
 * @param  array<array-key, mixed>  $query  The query string.
 * @return string The URL.
 */
function bsiUrl(string $name, array $query = []): string
{
    $url = cp_route($name, $query);

    return is_string($url) ? $url : '';
}

/**
 * The utility page's HTML, as the Control Panel page carries it, fetched as a super user.
 *
 * @return string The HTML.
 */
function bsiUtilityHtml(): string
{
    // Read the HTML the Inertia page carries
    $response = test()->actingAs(bsiUser())->get(bsiUrl('utilities.bynder'))->assertOk();
    $page = $response->viewData('page');
    $props = is_array($page) ? ($page['props'] ?? null) : null;

    return is_array($props) && is_string($props['html'] ?? null) ? $props['html'] : '';
}

/**
 * The message the utility was sent back with.
 *
 * @return mixed The flashed result.
 */
function bsiResult(): mixed
{
    return session(SignInController::RESULT_KEY);
}

it('sends the person to Bynder with a fresh state kept in the session', function (): void {
    // Start the sign-in
    $response = test()->actingAs(bsiUser())->get(bsiUrl('utilities.bynder.sign-in'));

    // Expect a redirect to the authorization endpoint carrying the state the session keeps, and the callback
    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $state = session(SignInController::STATE_KEY);
    $response->assertRedirect();
    expect(strtok($location, '?'))->toBe('https://portal.example.test/v6/authentication/oauth2/auth')
        ->and($state)->toBeString()
        ->and(strlen(is_string($state) ? $state : ''))->toBe(40)
        ->and($query['state'] ?? null)->toBe($state)
        ->and($query['redirect_uri'] ?? null)->toBe(SignInController::redirectUri())
        ->and(SignInController::redirectUri())->toEndWith('/utilities/bynder/callback');
    Http::assertNothingSent();
});

it('starts with a different state each time', function (): void {
    // Start twice
    test()->actingAs(bsiUser())->get(bsiUrl('utilities.bynder.sign-in'));
    $first = session(SignInController::STATE_KEY);
    test()->actingAs(bsiUser())->get(bsiUrl('utilities.bynder.sign-in'));

    // Expect a new state
    expect(session(SignInController::STATE_KEY))->not->toBe($first);
});

it('refuses to start where the grant is not the authorization code', function (array $settings): void {
    // Set the portal to another grant
    foreach ($settings as $key => $value) {
        config()->set("aether-bynder.{$key}", $value);
    }

    // Start the sign-in
    $response = test()->actingAs(bsiUser())->get(bsiUrl('utilities.bynder.sign-in'));

    // Expect a return to the utility with the reason, and no state kept
    $response->assertRedirect(bsiUrl('utilities.bynder'));
    expect(bsiResult())->toBe(['succeeded' => false, 'message' => 'Bynder sign-in is used only when BYNDER_GRANT is authorization_code and no BYNDER_PERMANENT_TOKEN is set.'])
        ->and(session(SignInController::STATE_KEY))->toBeNull();
})->with([
    'client credentials' => [['grant' => 'client_credentials']],
    'a permanent token' => [['permanent_token' => 'permanent-token-value']],
]);

it('refuses to start while a setting is missing', function (): void {
    // Leave out the client secret
    config()->set('aether-bynder.client_secret');

    // Start the sign-in
    $response = test()->actingAs(bsiUser())->get(bsiUrl('utilities.bynder.sign-in'));

    // Expect a return to the utility naming the variable, and no state kept
    $response->assertRedirect(bsiUrl('utilities.bynder'));

    $result = bsiResult();
    expect(is_array($result) ? $result['succeeded'] : null)->toBeFalse()
        ->and(is_array($result) && is_string($result['message']) ? $result['message'] : '')->toContain('BYNDER_CLIENT_SECRET')
        ->and(session(SignInController::STATE_KEY))->toBeNull();
});

it('stores the sign-in when the state matches, once', function (): void {
    // Answer the exchange with both tokens
    Http::fake([
        'portal.example.test/v6/authentication/oauth2/token' => Http::response(['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600]),
    ]);

    // Return from Bynder with the state the start kept
    $response = test()->actingAs(bsiUser())
        ->withSession([SignInController::STATE_KEY => 'state-value'])
        ->get(bsiUrl('utilities.bynder.callback', ['state' => 'state-value', 'code' => 'code-value']));

    // Expect the sign-in stored, the state used up, the code sent with the callback URL, and the utility saying so
    $response->assertRedirect(bsiUrl('utilities.bynder'));

    $exchange = Http::recorded()->first()[0] ?? null;
    expect(app(RefreshTokens::class)->get())->toBe('refresh-1')
        ->and(session(SignInController::STATE_KEY))->toBeNull()
        ->and($exchange instanceof Request ? $exchange->data()['code'] ?? null : null)->toBe('code-value')
        ->and($exchange instanceof Request ? $exchange->data()['redirect_uri'] ?? null : null)->toBe(SignInController::redirectUri())
        ->and(bsiResult())->toBe(['succeeded' => true, 'message' => 'Signed in to Bynder.']);
});

it('stores nothing and sends nothing when the state does not match', function (array $session, array $query): void {
    // Return from Bynder with a missing or different state
    Http::fake();
    $response = test()->actingAs(bsiUser())
        ->withSession($session)
        ->get(bsiUrl('utilities.bynder.callback', $query));

    // Expect no exchange, no sign-in, the state used up, and the utility saying nothing was stored
    $response->assertRedirect(bsiUrl('utilities.bynder'));
    Http::assertNothingSent();
    expect(app(RefreshTokens::class)->get())->toBeNull()
        ->and(session(SignInController::STATE_KEY))->toBeNull()
        ->and(bsiResult())->toBe(['succeeded' => false, 'message' => 'The Bynder sign-in could not be confirmed, so nothing was stored. Start it again from this page.']);
})->with([
    'a different state' => [[SignInController::STATE_KEY => 'state-value'], ['state' => 'other-value', 'code' => 'code-value']],
    'no state sent' => [[SignInController::STATE_KEY => 'state-value'], ['code' => 'code-value']],
    'none started' => [[], ['state' => 'state-value', 'code' => 'code-value']],
    'an empty state on both sides' => [[SignInController::STATE_KEY => ''], ['state' => '', 'code' => 'code-value']],
    'a state that is not a string' => [[SignInController::STATE_KEY => 'state-value'], ['state[]' => 'state-value', 'code' => 'code-value']],
]);

it('does not accept the same callback twice', function (): void {
    // Answer the exchange with both tokens
    Http::fake([
        'portal.example.test/v6/authentication/oauth2/token' => Http::response(['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600]),
    ]);

    // Return from Bynder, then replay the same callback
    $url = bsiUrl('utilities.bynder.callback', ['state' => 'state-value', 'code' => 'code-value']);
    test()->actingAs(bsiUser())->withSession([SignInController::STATE_KEY => 'state-value'])->get($url);
    test()->actingAs(bsiUser())->get($url);

    // Expect one exchange, and the replay refused
    Http::assertSentCount(1);
    $result = bsiResult();
    expect(is_array($result) ? $result['succeeded'] : null)->toBeFalse();
});

it('refuses an empty state or an empty code passed straight to the controller', function (array $session, array $query, string $message): void {
    // Build the callback request without the middleware that turns empty strings into null
    Http::fake();
    $request = Illuminate\Http\Request::create('/callback', 'GET', $query);
    $request->setLaravelSession(app('session.store'));
    foreach ($session as $key => $value) {
        $request->session()->put($key, $value);
    }

    // Call the controller
    app(SignInController::class)->callback($request);

    // Expect no exchange, nothing stored, and the matching message
    Http::assertNothingSent();
    expect(app(RefreshTokens::class)->get())->toBeNull()
        ->and(bsiResult())->toBe(['succeeded' => false, 'message' => $message]);
})->with([
    'an empty state on both sides' => [[SignInController::STATE_KEY => ''], ['state' => '', 'code' => 'code-value'], 'The Bynder sign-in could not be confirmed, so nothing was stored. Start it again from this page.'],
    'an empty code' => [[SignInController::STATE_KEY => 'state-value'], ['state' => 'state-value', 'code' => ''], 'Bynder did not complete the sign-in, so nothing was stored.'],
]);

it('stores nothing when Bynder sends an error or no code', function (array $query): void {
    // Return from Bynder with the right state and no usable code
    Http::fake();
    test()->actingAs(bsiUser())
        ->withSession([SignInController::STATE_KEY => 'state-value'])
        ->get(bsiUrl('utilities.bynder.callback', ['state' => 'state-value'] + $query));

    // Expect no exchange and no sign-in
    Http::assertNothingSent();
    expect(app(RefreshTokens::class)->get())->toBeNull()
        ->and(bsiResult())->toBe(['succeeded' => false, 'message' => 'Bynder did not complete the sign-in, so nothing was stored.']);
})->with([
    'declined' => [['error' => 'access_denied']],
    'an error beside a code' => [['error' => 'access_denied', 'code' => 'code-value']],
    'no code' => [[]],
    'an empty code' => [['code' => '']],
]);

it('reports a refused exchange without the code or a token, in the page or the log', function (): void {
    // Record every log line, and refuse the exchange
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message;
    });
    Http::fake([
        'portal.example.test/v6/authentication/oauth2/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'code code-value is invalid'], 400),
    ]);

    // Return from Bynder with the right state
    test()->actingAs(bsiUser())
        ->withSession([SignInController::STATE_KEY => 'state-value'])
        ->get(bsiUrl('utilities.bynder.callback', ['state' => 'state-value', 'code' => 'code-value']));

    // Expect the message to the utility, a warning naming the cause, and the code nowhere
    $logged = implode("\n", $lines);
    expect(bsiResult())->toBe(['succeeded' => false, 'message' => "Bynder did not accept the sign-in. Check the redirect URI registered for the portal's app, then sign in again."])
        ->and($logged)->toContain("Bynder sign-in failed: Bynder's token endpoint refused the sign-in with HTTP 400.")
        ->and($logged)->not->toContain('code-value')
        ->and($logged)->not->toContain('client-secret-value')
        ->and(app(RefreshTokens::class)->get())->toBeNull();
});

it('returns to the utility when the exchange cannot connect', function (): void {
    // Fail the connection to the token endpoint
    Http::fake(['portal.example.test/v6/authentication/oauth2/token' => Http::failedConnection()]);

    // Return from Bynder with the right state
    $response = test()->actingAs(bsiUser())
        ->withSession([SignInController::STATE_KEY => 'state-value'])
        ->get(bsiUrl('utilities.bynder.callback', ['state' => 'state-value', 'code' => 'code-value']));

    // Expect a return with the message, not an error page, and nothing stored
    $response->assertRedirect(bsiUrl('utilities.bynder'));
    expect(bsiResult())->toBe(['succeeded' => false, 'message' => "Bynder did not accept the sign-in. Check the redirect URI registered for the portal's app, then sign in again."])
        ->and(app(RefreshTokens::class)->get())->toBeNull();
});

it('serves the sign-in only to users who may open the utility', function (string $route): void {
    // Visit as a user with no permission
    Http::fake();
    $response = test()->actingAs(bsiUser(false))
        ->withSession([SignInController::STATE_KEY => 'state-value'])
        ->get(bsiUrl($route, ['state' => 'state-value', 'code' => 'code-value']));

    // Expect the Control Panel's refusal, no request, and nothing stored
    $response->assertRedirect(bsiUrl('index'));
    Http::assertNothingSent();
    expect(app(RefreshTokens::class)->get())->toBeNull();
})->with(['utilities.bynder.sign-in', 'utilities.bynder.callback']);

it('shows the utility whether someone has signed in, with the link and the redirect URI, and no token', function (): void {
    // Before a sign-in, then after one
    $before = bsiUtilityHtml();
    app(RefreshTokens::class)->put('refresh-plain-value');
    $after = bsiUtilityHtml();

    // Expect the signed-out and signed-in states, the sign-in link and the redirect URI, and the token nowhere
    expect($before)->toContain('data-sign-in-status="signed-out"')
        ->and($before)->toContain('href="'.e(bsiUrl('utilities.bynder.sign-in')).'"')
        ->and($before)->toContain(e(SignInController::redirectUri()))
        ->and($after)->toContain('data-sign-in-status="signed-in"')
        ->and($after)->not->toContain('refresh-plain-value')
        ->and($after)->not->toContain('client-secret-value');
});

it('shows no sign-in section on a client-credentials portal', function (): void {
    // Set the portal to client credentials
    config()->set('aether-bynder.grant', 'client_credentials');

    // Expect no sign-in section
    expect(bsiUtilityHtml())->not->toContain('data-sign-in');
});

it('shows the message the callback returned with', function (bool $succeeded, string $marker): void {
    // Open the utility with a result flashed
    $response = test()->actingAs(bsiUser())
        ->withSession([SignInController::RESULT_KEY => ['succeeded' => $succeeded, 'message' => 'Message <b>text</b>']])
        ->get(bsiUrl('utilities.bynder'))
        ->assertOk();
    $page = $response->viewData('page');
    $props = is_array($page) ? ($page['props'] ?? null) : null;
    $html = is_array($props) && is_string($props['html'] ?? null) ? $props['html'] : '';

    // Expect the message, escaped, marked as it went
    expect($html)->toContain($marker)
        ->and($html)->toContain('Message &lt;b&gt;text&lt;/b&gt;');
})->with([
    'succeeded' => [true, 'data-sign-in-result="succeeded"'],
    'failed' => [false, 'data-sign-in-result="failed"'],
]);
