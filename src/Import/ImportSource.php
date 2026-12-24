<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * Describes the file an import copies for a Bynder asset.
 *
 * The importer takes the description through this interface, so another
 * source (a different derivative, or a reference rather than a copy, which
 * UAMS-Web/aether-bynder#11 decides) can stand in without changing it.
 */
interface ImportSource
{
    /**
     * Describe the file to import for a Bynder asset.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return SourceFile Where to download it from, and what to call it.
     *
     * @throws ImportFailed When the asset has no file to import.
     * @throws BynderRequestFailed When Bynder cannot describe the asset.
     * @throws MissingConfiguration When the connection is not configured.
     */
    public function describe(string $bynderId): SourceFile;
}
