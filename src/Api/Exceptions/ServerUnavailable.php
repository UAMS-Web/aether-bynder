<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api\Exceptions;

/**
 * Bynder kept answering with a transient server error, or could not be
 * reached, after every retry the configuration allows, or asked for a wait
 * longer than the request may wait; or another request's refresh of the
 * stored sign-in held the refresh lock longer than a request waits.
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

    /**
     * Build the exception when Bynder asks for a wait longer than the limit.
     *
     * @param  string  $path  The API path requested.
     * @param  int  $seconds  The wait Bynder asked for in `Retry-After`.
     * @param  int  $limit  The longest wait allowed, in seconds.
     * @param  int  $status  The HTTP status of the answer.
     * @return self The exception.
     */
    public static function waitTooLong(string $path, int $seconds, int $limit, int $status): self
    {
        return new self("Bynder was unavailable for {$path} (HTTP {$status}) and asked for a wait of {$seconds} seconds, longer than the {$limit} seconds a web request waits.", $status);
    }

    /**
     * Build the exception when another request's refresh of the stored sign-in
     * holds the refresh lock longer than a request waits.
     *
     * @param  int  $seconds  How long the request waited.
     * @return self The exception.
     */
    public static function refreshBusy(int $seconds): self
    {
        return new self("Another request was still refreshing the Bynder sign-in after {$seconds} seconds.");
    }
}
