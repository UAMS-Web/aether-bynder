<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api\Exceptions;

/**
 * Bynder kept answering HTTP 429 after every retry the configuration allows,
 * or asked for a wait longer than the request may wait.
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

    /**
     * Build the exception when Bynder asks for a wait longer than the limit.
     *
     * @param  string  $path  The API path requested.
     * @param  int  $seconds  The wait Bynder asked for in `Retry-After`.
     * @param  int  $limit  The longest wait allowed, in seconds.
     * @return self The exception.
     */
    public static function waitTooLong(string $path, int $seconds, int $limit): self
    {
        return new self("Bynder rate-limited the request for {$path} and asked for a wait of {$seconds} seconds, longer than the {$limit} seconds a web request waits; try again in a few minutes.", 429);
    }
}
