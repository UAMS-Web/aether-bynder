<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api\Exceptions;

/**
 * Bynder refused the credentials: the token endpoint turned them down, or a
 * request was refused again after a fresh token.
 */
final class AuthenticationFailed extends BynderRequestFailed
{
    /**
     * Build the exception for a request Bynder refused.
     *
     * @param  string  $path  The API path requested.
     * @param  int  $status  The HTTP status, 401 or 403.
     * @param  string  $credential  What to check, such as `BYNDER_PERMANENT_TOKEN`.
     * @return self The exception.
     */
    public static function refused(string $path, int $status, string $credential): self
    {
        return new self("Bynder refused the request for {$path} with HTTP {$status}. Check {$credential} and the scopes the portal grants them.", $status);
    }

    /**
     * Build the exception for a token request Bynder refused or answered without a token.
     *
     * @param  ?int  $status  The HTTP status of the token request, or null when it succeeded without a token.
     * @return self The exception.
     */
    public static function tokenRefused(?int $status): self
    {
        // Say whether the request was refused or the answer held no token
        $what = $status === null ? 'answered without an access token' : "refused it with HTTP {$status}";

        return new self("Bynder's token endpoint {$what}. Check BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.", $status ?? 0);
    }

    /**
     * Build the exception for an authorization-code portal nobody has signed in to.
     *
     * @return self The exception.
     */
    public static function notSignedIn(): self
    {
        return new self('Bynder is set to sign in with an authorization code, and nobody has signed in yet. Sign in from the Bynder utility.');
    }

    /**
     * Build the exception for a stored sign-in the token endpoint no longer accepts.
     *
     * @param  int  $status  The HTTP status of the refresh request.
     * @return self The exception.
     */
    public static function signInExpired(int $status): self
    {
        return new self("Bynder's token endpoint refused the stored sign-in with HTTP {$status}. Sign in again from the Bynder utility.", $status);
    }

    /**
     * Build the exception for a sign-in the token endpoint refused or answered without both tokens.
     *
     * @param  ?int  $status  The HTTP status of the exchange, or null when it succeeded without both tokens.
     * @return self The exception.
     */
    public static function signInRefused(?int $status): self
    {
        // Say whether the exchange was refused or the answer lacked a token
        $what = $status === null ? 'answered the sign-in without an access token and a refresh token' : "refused the sign-in with HTTP {$status}";

        return new self("Bynder's token endpoint {$what}. Check BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET, the redirect URI registered for the portal's app, and that it may grant the offline scope.", $status ?? 0);
    }
}
