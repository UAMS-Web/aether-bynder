<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api\Exceptions;

/**
 * Bynder kept answering HTTP 429 after every retry the configuration allows.
 */
final class RateLimited extends BynderRequestFailed
{
    /**
     * Build the exception once the retries are spent.
     *
     * @param  string  $path  The API path requested.
     * @param  int  $retries  How many retries were made.
     * @return self The exception.
     */
    public static function afterRetries(string $path, int $retries): self
    {
        return new self("Bynder rate-limited the request for {$path} after {$retries} retries. Bynder pauses a client that exceeds its limit; try again in a few minutes.", 429);
    }
}
