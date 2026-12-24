<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

/**
 * Where the file of a Bynder asset is downloaded from, and what to call it.
 */
final readonly class SourceFile
{
    /**
     * @param  string  $url  The URL the file is downloaded from.
     * @param  string  $name  The asset's name, before it is made safe for a filename.
     * @param  string  $extension  The file's extension, without the dot.
     */
    public function __construct(
        public string $url,
        public string $name,
        public string $extension,
    ) {}
}
