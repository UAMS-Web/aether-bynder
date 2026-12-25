<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use RuntimeException;

/**
 * An import that could not be completed. The message names the Bynder asset
 * and the cause, and never a URL, a token or a file's contents.
 */
final class ImportFailed extends RuntimeException
{
    /**
     * Build the exception for an empty Bynder id.
     *
     * @return self The exception.
     */
    public static function emptyId(): self
    {
        return new self('A Bynder asset id is needed to import an asset.');
    }

    /**
     * Build the exception for a missing or unknown asset container.
     *
     * @param  ?string  $handle  The configured handle, or null when none is set.
     * @return self The exception.
     */
    public static function noContainer(?string $handle): self
    {
        return new self($handle === null
            ? 'No asset container is set for Bynder imports. Set BYNDER_CONTAINER to the handle of one.'
            : "The asset container {$handle} that BYNDER_CONTAINER names does not exist.");
    }

    /**
     * Build the exception for a derivative the asset does not have.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  string  $derivative  The derivative BYNDER_DERIVATIVE names.
     * @return self The exception.
     */
    public static function noDerivative(string $bynderId, string $derivative): self
    {
        return new self("The Bynder asset {$bynderId} has no {$derivative} derivative, which BYNDER_DERIVATIVE names.");
    }

    /**
     * Build the exception for a file whose name has no usable extension.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return self The exception.
     */
    public static function noExtension(string $bynderId): self
    {
        return new self("The file of the Bynder asset {$bynderId} has no extension to save it with.");
    }

    /**
     * Build the exception for a download that failed.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  ?int  $status  The HTTP status, or null when no connection was made.
     * @return self The exception.
     */
    /**
     * The Bynder id is made only of dots, which no Bynder asset has.
     *
     * @param  string  $bynderId  The id.
     * @return self The exception.
     */
    public static function invalidId(string $bynderId): self
    {
        return new self("The Bynder asset id {$bynderId} is not valid.");
    }

    /**
     * The file's type is not one Statamic allows to be uploaded.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  string  $extension  The file's extension.
     * @return self The exception.
     */
    public static function notAllowed(string $bynderId, string $extension): self
    {
        return new self("The file of the Bynder asset {$bynderId} is a .{$extension} file, which Statamic does not allow to be uploaded. Nothing was saved.");
    }

    public static function download(string $bynderId, ?int $status): self
    {
        $cause = $status === null ? 'no connection' : "HTTP {$status}";

        return new self("The file of the Bynder asset {$bynderId} could not be downloaded ({$cause}). Nothing was saved.");
    }

    /**
     * Build the exception for a download, or a redirect of one, to a host
     * that is not a public address (UAMS-Web/aether-bynder#36).
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  string  $host  The host the download would have reached.
     * @return self The exception.
     */
    public static function refusedHost(string $bynderId, string $host): self
    {
        return new self("The file of the Bynder asset {$bynderId} is served from {$host}, which is not a public address, so it was not downloaded. Nothing was saved.");
    }

    /**
     * Build the exception for a download, or a redirect of one, to a location
     * that is not an HTTP or HTTPS URL with a plain ASCII host. The location is
     * left out, since it can carry a signature.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return self The exception.
     */
    public static function refusedLocation(string $bynderId): self
    {
        return new self("The file of the Bynder asset {$bynderId} is served from a location that is not an HTTP or HTTPS address with a plain host name, so it was not downloaded. Nothing was saved.");
    }

    /**
     * Build the exception for a download, or a redirect of one, to a host
     * name that does not resolve.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  string  $host  The host the download would have reached.
     * @return self The exception.
     */
    public static function unresolvedHost(string $bynderId, string $host): self
    {
        return new self("The file of the Bynder asset {$bynderId} is served from {$host}, which could not be resolved. Nothing was saved.");
    }

    /**
     * Build the exception for an upload a listener refused.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return self The exception.
     */
    public static function refused(string $bynderId): self
    {
        return new self("Saving the Bynder asset {$bynderId} was stopped by a listener on Statamic's asset events. Nothing was saved.");
    }

    /**
     * Build the exception for an import of the same asset that is still running.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return self The exception.
     */
    public static function busy(string $bynderId): self
    {
        return new self("Another import of the Bynder asset {$bynderId} is still running. Try again shortly.");
    }

    /**
     * Build the exception for a folder with no free filename left.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return self The exception.
     */
    public static function noFreeName(string $bynderId): self
    {
        return new self("No free filename was found for the Bynder asset {$bynderId}. Nothing was saved.");
    }

    /**
     * Build the exception for a replacement file that could not be staged or
     * written over the asset's file.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return self The exception.
     */
    public static function notWritten(string $bynderId): self
    {
        return new self("The new file of the Bynder asset {$bynderId} could not be written over the imported one. Check that the asset container's disk can be written to.");
    }

    /**
     * Build the exception for a replacement file of another type than the
     * asset's, which Statamic cannot write under the asset's path.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  string  $current  The asset's extension.
     * @param  string  $replacement  The replacement file's extension.
     * @return self The exception.
     */
    public static function extensionChanged(string $bynderId, string $current, string $replacement): self
    {
        return new self("The file of the Bynder asset {$bynderId} is now a .{$replacement} file, and the imported asset is a .{$current} file. Import it again to bring in the new file.");
    }
}
