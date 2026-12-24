<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api\Exceptions;

/**
 * Bynder kept answering with a transient server error, or could not be
 * reached, after every retry the configuration allows.
 */
final class ServerUnavailable extends BynderRequestFailed
{
    /**
     * Build the exception once the retries are spent.
     *
     * @param  string  $path  The API path requested.
     * @param  int  $retries  How many retries were made.
     * @param  ?int  $status  The last HTTP status, or null when no connection was made.
     * @return self The exception.
     */
    public static function afterRetries(string $path, int $retries, ?int $status): self
    {
        // Name the last answer, or the missing connection
        $last = $status === null ? 'no connection' : "HTTP {$status}";

        return new self("Bynder was unavailable for {$path} after {$retries} retries (last: {$last}).", $status ?? 0);
    }
}
