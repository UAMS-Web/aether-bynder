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
     * @param  bool  $permanentToken  Whether the request used the permanent token.
     * @return self The exception.
     */
    public static function refused(string $path, int $status, bool $permanentToken): self
    {
        // Say which credential to check
        $credential = $permanentToken ? 'BYNDER_PERMANENT_TOKEN' : 'BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET';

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
}
