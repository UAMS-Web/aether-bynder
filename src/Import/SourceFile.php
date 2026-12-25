<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

/**
 * Where the file of a Bynder asset is downloaded from, what to call it, and
 * the metadata the import maps onto the asset's fields.
 */
final readonly class SourceFile
{
    /**
     * @param  string  $url  The URL the file is downloaded from.
     * @param  string  $name  The asset's name, before it is made safe for a filename.
     * @param  string  $extension  The file's extension, without the dot.
     * @param  array<string, list<string>>  $metadata  Values to map onto the asset's fields, keyed by source as `Mapping\BynderMetadata` names them.
     * @param  ?string  $fingerprint  What tells this file apart from one that replaces it at the source, or null when the source gives nothing to tell them by.
     */
    public function __construct(
        public string $url,
        public string $name,
        public string $extension,
        public array $metadata = [],
        public ?string $fingerprint = null,
    ) {}
}
