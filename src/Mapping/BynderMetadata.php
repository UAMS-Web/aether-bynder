<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Mapping;

use UAMSWeb\Aether\Bynder\Api\Media;

/**
 * The Bynder values a mapping can name, keyed by source:
 *
 * - `name`, `description` and `copyright`: the asset's own fields.
 * - `tags`: its tags.
 * - `property:<name>`: a metaproperty's values, by the metaproperty's name,
 *   as `php artisan aether-bynder:metaproperties` lists it.
 *
 * Each source holds a list of strings; a source with no value is left out.
 */
final class BynderMetadata
{
    /**
     * The prefix of a metaproperty's source.
     */
    public const string PROPERTY_PREFIX = 'property:';

    /**
     * The sources taken from the asset's own fields.
     */
    public const array FIELDS = ['name', 'description', 'copyright', 'tags'];

    /**
     * The mappable values of a Bynder asset.
     *
     * @param  Media  $media  The asset.
     * @return array<string, list<string>> The values, keyed by source.
     */
    public static function fromMedia(Media $media): array
    {
        // Take the asset's own fields, and its tags
        $metadata = [
            'name' => [$media->name],
            'description' => $media->description === null ? [] : [$media->description],
            'copyright' => $media->copyright === null ? [] : [$media->copyright],
            'tags' => $media->tags,
        ];

        // Add each metaproperty under its prefixed name
        foreach ($media->metaproperties as $name => $values) {
            $metadata[self::PROPERTY_PREFIX.$name] = $values;
        }

        // Leave out a source with no value
        return array_filter($metadata, static fn (array $values): bool => $values !== []);
    }
}
