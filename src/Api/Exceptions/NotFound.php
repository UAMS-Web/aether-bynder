<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api\Exceptions;

/**
 * Bynder has nothing at the requested path, such as an asset id it does not know.
 */
final class NotFound extends BynderRequestFailed
{
    /**
     * Build the exception for a path Bynder answered with HTTP 404.
     *
     * @param  string  $path  The API path requested.
     * @return self The exception.
     */
    public static function at(string $path): self
    {
        return new self("Bynder found nothing at {$path}.", 404);
    }
}
