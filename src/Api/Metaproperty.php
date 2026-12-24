<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;

/**
 * One Bynder metaproperty and its options.
 */
final readonly class Metaproperty
{
    /**
     * @param  string  $id  The metaproperty id.
     * @param  string  $name  Its name, which media items use in `property_<name>`.
     * @param  string  $label  Its label, for people.
     * @param  ?string  $type  Its type, as Bynder gives it, if any.
     * @param  list<MetapropertyOption>  $options  Its options.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $label,
        public ?string $type,
        public array $options,
    ) {}

    /**
     * Normalize one metaproperty from a decoded answer.
     *
     * @param  array<array-key, mixed>  $data  The metaproperty.
     * @param  string  $fallbackName  The key Bynder filed it under, used when it carries no name.
     * @param  string  $path  The API path it came from, for the error message.
     * @return self The metaproperty.
     *
     * @throws BynderRequestFailed When it has no id.
     */
    public static function fromArray(array $data, string $fallbackName, string $path): self
    {
        // A metaproperty without an id cannot be matched to the options media carry
        $id = Read::string($data, 'id');
        if ($id === null) {
            throw BynderRequestFailed::unreadable($path, 'a metaproperty id');
        }

        // Name it from its own field, else from the key it was filed under
        $name = Read::string($data, 'name') ?? $fallbackName;

        return new self(
            id: $id,
            name: $name,
            label: Read::string($data, 'label') ?? $name,
            type: Read::string($data, 'type'),
            options: self::options($data),
        );
    }

    /**
     * The options that carry an id.
     *
     * @param  array<array-key, mixed>  $data  The metaproperty.
     * @return list<MetapropertyOption> The options, in order.
     */
    private static function options(array $data): array
    {
        // Keep each option that is an array with an id
        $options = [];
        $items = $data['options'] ?? null;
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = Read::string($item, 'id');
            if ($id === null) {
                continue;
            }

            $name = Read::string($item, 'name') ?? $id;
            $options[] = new MetapropertyOption($id, $name, Read::string($item, 'label') ?? $name);
        }

        return $options;
    }
}
