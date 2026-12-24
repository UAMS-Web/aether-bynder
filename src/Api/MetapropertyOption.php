<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

/**
 * One option of a Bynder metaproperty.
 */
final readonly class MetapropertyOption
{
    /**
     * @param  string  $id  The option id.
     * @param  string  $name  The option's name, as media items carry it.
     * @param  string  $label  The option's label, for people.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $label,
    ) {}
}
