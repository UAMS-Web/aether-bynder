<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Mapping;

use Illuminate\Support\Facades\Log;

/**
 * Which Bynder source fills which asset field in a container, read from the
 * `aether-bynder.mapping` and `aether-bynder.container_mappings` settings.
 *
 * A container's own mapping is laid over the default one field by field, and
 * a field it maps to null is left out, so a container can drop a default. An
 * entry that is not a field handle mapped to a known source or to null is
 * left out with a warning, so a mistyped source does not fail silently.
 */
final class FieldMapping
{
    /**
     * The mapping for a container.
     *
     * @param  string  $container  The container's handle.
     * @return array<string, string> Bynder sources, keyed by the field handle they fill.
     */
    public static function forContainer(string $container): array
    {
        // Lay the container's mapping over the default one
        $containers = config('aether-bynder.container_mappings');
        $own = is_array($containers) ? $containers[$container] ?? [] : [];
        $merged = array_replace(
            self::entries(config('aether-bynder.mapping'), 'aether-bynder.mapping'),
            is_array($own) ? self::entries($own, 'aether-bynder.container_mappings.'.$container) : [],
        );

        // Leave out a field mapped to nothing
        return array_filter($merged, static fn (?string $source): bool => $source !== null);
    }

    /**
     * The usable entries of a configured mapping: string handles mapped to a
     * known source, trimmed, or to null. Each other entry is logged.
     *
     * @param  mixed  $mapping  The configured mapping.
     * @param  string  $setting  The setting it was read from, for the warning.
     * @return array<string, ?string> The entries.
     */
    private static function entries(mixed $mapping, string $setting): array
    {
        $entries = [];
        foreach (is_array($mapping) ? $mapping : [] as $handle => $source) {
            $source = is_string($source) ? trim($source) : $source;
            if (is_string($handle) && ($source === null || (is_string($source) && self::isSource($source)))) {
                $entries[$handle] = $source;

                continue;
            }

            Log::warning('A Bynder mapping entry is not a field handle mapped to a known source, so it was ignored.', [
                'setting' => $setting,
                'field' => $handle,
                'source' => is_string($source) ? $source : get_debug_type($source),
            ]);
        }

        return $entries;
    }

    /**
     * Whether a source names a Bynder value `BynderMetadata` gives.
     *
     * @param  string  $source  The source.
     * @return bool True for an asset field or a named metaproperty.
     */
    private static function isSource(string $source): bool
    {
        return in_array($source, ['name', 'description', 'copyright', 'tags'], true)
            || (str_starts_with($source, BynderMetadata::PROPERTY_PREFIX) && strlen($source) > strlen(BynderMetadata::PROPERTY_PREFIX));
    }
}
