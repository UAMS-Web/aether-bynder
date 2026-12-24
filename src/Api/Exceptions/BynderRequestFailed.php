<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api\Exceptions;

use RuntimeException;

/**
 * A request to the Bynder API did not succeed.
 *
 * The base of the client's exceptions, so a caller can catch every Bynder
 * failure at once. Its message names the API path and the HTTP status, never
 * a header, a token or a query string.
 */
class BynderRequestFailed extends RuntimeException
{
    /**
     * Build the exception for an answer the client does not handle otherwise.
     *
     * @param  string  $path  The API path requested.
     * @param  int  $status  The HTTP status Bynder answered with.
     * @return self The exception.
     */
    public static function status(string $path, int $status): self
    {
        return new self("Bynder answered HTTP {$status} for {$path}.", $status);
    }

    /**
     * Build the exception for a successful answer the client cannot read.
     *
     * @param  string  $path  The API path requested.
     * @param  string  $expected  What the answer was expected to hold.
     * @return self The exception.
     */
    public static function unreadable(string $path, string $expected): self
    {
        return new self("Bynder's answer for {$path} did not hold {$expected}.");
    }
}
