<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Mapping;

/**
 * Which Bynder source fills which asset field in a container, read from the
 * `aether-bynder.mapping` and `aether-bynder.container_mappings` settings.
 *
 * A container's own mapping is laid over the default one field by field, and
 * a field it maps to null is left out, so a container can drop a default.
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
        $merged = array_replace(self::entries(config('aether-bynder.mapping')), is_array($own) ? self::entries($own) : []);

        // Leave out a field mapped to nothing
        return array_filter($merged, static fn (?string $source): bool => $source !== null);
    }

    /**
     * The usable entries of a configured mapping: string handles mapped to a
     * non-empty string source, or to null.
     *
     * @param  mixed  $mapping  The configured mapping.
     * @return array<string, ?string> The entries.
     */
    private static function entries(mixed $mapping): array
    {
        $entries = [];
        foreach (is_array($mapping) ? $mapping : [] as $handle => $source) {
            if (is_string($handle) && ($source === null || (is_string($source) && trim($source) !== ''))) {
                $entries[$handle] = $source === null ? null : trim($source);
            }
        }

        return $entries;
    }
}
