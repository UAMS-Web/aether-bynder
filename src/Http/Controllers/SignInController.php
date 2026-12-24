<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * The authorization-code sign-in of the Bynder utility (UAMS-Web/aether-bynder#23).
 *
 * `start` sends the person to the portal's sign-in page with a fresh `state`
 * kept in the session; `callback` stores the sign-in only when the `state`
 * Bynder sends back matches, and returns to the utility with a message. No
 * code or token reaches a message, a log line or the page.
 */
final readonly class SignInController
{
    /**
     * The session key of the `state` a sign-in was started with.
     */
    public const string STATE_KEY = 'aether-bynder.sign-in-state';

    /**
     * The session key of the message the utility shows after a sign-in.
     */
    public const string RESULT_KEY = 'aether-bynder.sign-in-result';

    /**
     * @param  Client  $client  The Bynder API client.
     * @param  Configuration  $configuration  The add-on's settings.
     */
    public function __construct(private Client $client, private Configuration $configuration) {}

    /**
     * Send the person to the portal's sign-in page.
     *
     * @param  Request  $request  The request, whose session keeps the `state`.
     * @return RedirectResponse To the portal, or back to the utility with a message.
     */
    public function start(Request $request): RedirectResponse
    {
        // Sign in only on a portal set to the authorization-code grant
        if (! $this->configuration->usesAuthorizationCode()) {
            return $this->back(false, __('Bynder sign-in is used only when BYNDER_GRANT is authorization_code and no BYNDER_PERMANENT_TOKEN is set.'));
        }

        // Keep a fresh state for the callback to match, and send the person to Bynder
        $state = Str::random(40);
        try {
            $url = $this->client->authorizationUrl(self::redirectUri(), $state);
        } catch (MissingConfiguration $missingConfiguration) {
            return $this->back(false, $missingConfiguration->getMessage());
        }

        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($url);
    }

    /**
     * Store the sign-in Bynder sends back, when its `state` matches.
     *
     * @param  Request  $request  The callback, with `state` and `code`, or `error`.
     * @return RedirectResponse Back to the utility with a message.
     */
    public function callback(Request $request): RedirectResponse
    {
        // Take the expected state once, so a callback cannot be replayed
        $expected = $request->session()->pull(self::STATE_KEY);
        $state = $request->query('state');
        if (! is_string($expected) || $expected === '' || ! is_string($state) || ! hash_equals($expected, $state)) {
            return $this->back(false, __('The Bynder sign-in could not be confirmed, so nothing was stored. Start it again from this page.'));
        }

        // A person who declined, or a portal that refused, sends an error and no code
        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            return $this->back(false, __('Bynder did not complete the sign-in, so nothing was stored.'));
        }

        // Exchange the code; a failure names the cause and never the code or a token
        try {
            $this->client->completeSignIn($code, self::redirectUri());
        } catch (MissingConfiguration|BynderRequestFailed $exception) {
            Log::warning('Bynder sign-in failed: '.$exception->getMessage());

            return $this->back(false, __("Bynder did not accept the sign-in. Check the redirect URI registered for the portal's app, then sign in again."));
        }

        return $this->back(true, __('Signed in to Bynder.'));
    }

    /**
     * The callback's URL, which the portal's app must list as a redirect URI.
     *
     * @return string The URL.
     */
    public static function redirectUri(): string
    {
        $url = cp_route('utilities.bynder.callback');

        // `cp_route` returns the URL as a string once the route is registered, which the routes are
        // before any request reaches this controller; the empty fallback only satisfies its mixed type
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return is_string($url) ? $url : '';
    }

    /**
     * Return to the utility with a message for it to show.
     *
     * @param  bool  $succeeded  Whether the sign-in succeeded.
     * @param  string  $message  The message.
     * @return RedirectResponse To the utility.
     */
    private function back(bool $succeeded, string $message): RedirectResponse
    {
        $url = cp_route('utilities.bynder');

        return redirect(is_string($url) ? $url : '/')->with(self::RESULT_KEY, ['succeeded' => $succeeded, 'message' => $message]);
    }
}
