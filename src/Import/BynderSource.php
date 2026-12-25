<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Media;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\Mapping\BynderMetadata;

/**
 * Describes the original file of a Bynder asset, or the derivative that
 * BYNDER_DERIVATIVE names, as Bynder lists it among the asset's thumbnails.
 */
final readonly class BynderSource implements ImportSource
{
    /**
     * @param  Client  $client  The Bynder API client.
     * @param  Configuration  $configuration  The add-on's settings.
     */
    public function __construct(private Client $client, private Configuration $configuration) {}

    /**
     * {@inheritDoc}
     */
    public function describe(string $bynderId): SourceFile
    {
        // Read the asset for its name, and its derivatives
        $media = $this->client->media($bynderId);

        // Take the configured derivative, or the original's download location
        $derivative = $this->configuration->value('derivative');
        if ($derivative === null) {
            $url = $this->client->downloadUrl($bynderId);
        } else {
            $url = $media->thumbnails[$derivative] ?? throw ImportFailed::noDerivative($bynderId, $derivative);
        }

        return new SourceFile($url, $media->name, self::extension($bynderId, $url), BynderMetadata::fromMedia($media), self::fingerprint($media, $derivative));
    }

    /**
     * What tells the file an import takes from a Bynder asset apart from one
     * that replaces it in Bynder (UAMS-Web/aether-bynder#53): the configured
     * derivative's URL, or for the original the id Bynder gives its active
     * file version (UAMS-Web/aether-bynder#59), falling back to its size in
     * bytes. The original's download location is signed afresh on each
     * request, so its URL tells nothing apart, and a size alone misses a
     * replacement of the same size.
     *
     * @param  Media  $media  The Bynder asset.
     * @param  ?string  $derivative  The configured derivative, or null for the original.
     * @return ?string The fingerprint, or null when Bynder sends neither a file version nor a size for the original, or lists no such derivative.
     */
    public static function fingerprint(Media $media, ?string $derivative): ?string
    {
        if ($derivative !== null) {
            $url = $media->thumbnails[$derivative] ?? null;

            return $url === null ? null : 'url:'.$url;
        }

        if ($media->originalItem !== null) {
            return 'item:'.$media->originalItem;
        }

        return $media->fileSize === null ? null : 'size:'.$media->fileSize;
    }

    /**
     * The extension of the file a URL names, in lowercase.
     *
     * @param  string  $bynderId  The Bynder asset's id, for the error.
     * @param  string  $url  The URL.
     * @return string The extension, letters and digits only.
     *
     * @throws ImportFailed When the URL names no file with a usable extension.
     */
    private static function extension(string $bynderId, string $url): string
    {
        // Read the extension from the path, leaving out a query such as a signature
        // A URL with no path gives null, which the cast makes empty and the check below refuses
        // @pest-mutate-ignore: RemoveStringCast
        $path = (string) parse_url($url, PHP_URL_PATH);
        $extension = strtolower(pathinfo(rawurldecode($path), PATHINFO_EXTENSION));
        if (preg_match('/^[a-z0-9]{1,10}$/', $extension) !== 1) {
            throw ImportFailed::noExtension($bynderId);
        }

        return $extension;
    }
}
