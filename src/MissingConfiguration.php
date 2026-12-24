<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder;

use RuntimeException;

/**
 * Thrown when the Bynder connection is used before its settings are present.
 *
 * Raised before any request is made, so a site without the settings gets a
 * message naming the environment variables to set rather than an error from
 * the HTTP layer.
 */
final class MissingConfiguration extends RuntimeException
{
    /**
     * Build the exception for the environment variables that are not set.
     *
     * @param  non-empty-list<string>  $variables  The missing environment variables.
     * @param  bool  $tokenAllowed  Whether a permanent token would stand in for the OAuth client.
     * @return self The exception, with a message naming each variable.
     */
    public static function forVariables(array $variables, bool $tokenAllowed): self
    {
        // Name every missing variable
        $message = 'The Bynder connection is not configured. Set '.implode(', ', $variables).' in the environment.';

        // Say that a permanent token can replace the OAuth client
        if ($tokenAllowed) {
            $message .= ' BYNDER_PERMANENT_TOKEN may be set in place of BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.';
        }

        return new self($message);
    }
}
