<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use Statamic\Assets\Asset;

/**
 * The Statamic asset an import produced, and whether it created it.
 */
final readonly class ImportResult
{
    /**
     * @param  Asset  $asset  The asset holding the Bynder asset's file.
     * @param  bool  $created  True when this import created it, false when it already existed.
     */
    public function __construct(public Asset $asset, public bool $created) {}
}
