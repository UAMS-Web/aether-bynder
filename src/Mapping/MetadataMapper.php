<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Mapping;

use Illuminate\Support\Facades\Log;
use Statamic\Assets\Asset;
use Statamic\Fields\Field;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;

/**
 * Writes Bynder metadata into an asset's blueprint fields, as a mapping names
 * them (UAMS-Web/aether-bynder#8).
 *
 * It writes only mapped fields that the asset's blueprint has, and never
 * overwrites a value an editor has entered or cleared: the value it writes to
 * each field is recorded under `bynder_mapped`, and a field is written again
 * only while it still holds that value, or while it is empty and was never
 * written. A text, textarea or markdown field takes the values joined with a
 * comma, and a list or taggable field takes them as a list. A field with
 * options (a select, checkboxes, a radio or a button group) takes the values
 * that match an option's key or label, ignoring case, and a select that allows
 * custom values also takes the rest; a value that matches no option is logged
 * in a notice, and the field is left as it is when none match. A field of any
 * other type is left as it is, with a notice. The asset is not saved here.
 */
final class MetadataMapper
{
    /**
     * The asset data key that records what the mapper wrote to each field.
     */
    public const string MAPPED_KEY = 'bynder_mapped';

    /**
     * Field types whose value is one or more of the field's options.
     */
    private const array OPTION_TYPES = ['select', 'checkboxes', 'radio', 'button_group'];

    /**
     * Field types whose value is one string.
     */
    private const array TEXT_TYPES = ['text', 'textarea', 'markdown'];

    /**
     * Field types whose value is a list of strings.
     */
    private const array LIST_TYPES = ['list', 'taggable'];

    /**
     * Write the mapped Bynder values into the asset's fields.
     *
     * @param  Asset  $asset  The asset, saved or not.
     * @param  array<string, list<string>>  $metadata  Bynder values keyed by source, as `BynderMetadata` gives them.
     * @param  array<string, string>  $mapping  Bynder sources keyed by the field handle they fill, as `FieldMapping` gives them.
     * @return list<string> The handles of the fields written.
     */
    public function apply(Asset $asset, array $metadata, array $mapping): array
    {
        // Read what this mapper wrote before
        $recorded = $asset->get(self::MAPPED_KEY);
        $mapped = is_array($recorded) ? $recorded : [];
        $written = [];

        foreach ($mapping as $handle => $source) {
            // Map only a source with a value, onto a field the blueprint has
            $values = $metadata[$source] ?? [];
            $field = $asset->blueprint()->field($handle);
            if ($values === [] || ! $field instanceof Field) {
                continue;
            }

            // Keep a value an editor has entered, and a field an editor cleared after it was written
            $current = $asset->get($handle);
            $edited = self::isEmpty($current) ? array_key_exists($handle, $mapped) : $current !== ($mapped[$handle] ?? null);
            if ($edited) {
                continue;
            }

            // Write the value in the field's shape, unless no option matches
            $value = $this->value($asset, $handle, $field, $values);
            if ($value === null) {
                continue;
            }

            $asset->set($handle, $value);
            $mapped[$handle] = $value;
            $written[] = $handle;
        }

        // Record what was written, for the next run
        if ($written !== []) {
            $asset->set(self::MAPPED_KEY, $mapped);
        }

        return $written;
    }

    /**
     * The value to write into a field.
     *
     * @param  Asset  $asset  The asset, named in a notice.
     * @param  string  $handle  The field's handle, named in a notice.
     * @param  Field  $field  The field.
     * @param  non-empty-list<string>  $values  The Bynder values.
     * @return string|list<string>|null The value, or null when the field is left as it is.
     */
    private function value(Asset $asset, string $handle, Field $field, array $values): string|array|null
    {
        $type = $field->type();
        if (in_array($type, self::LIST_TYPES, true)) {
            return $values;
        }

        if (in_array($type, self::TEXT_TYPES, true)) {
            return implode(', ', $values);
        }

        // Leave a field of a type the mapper cannot shape a value for, saying so
        if (! in_array($type, self::OPTION_TYPES, true)) {
            Log::notice('An asset field is of a type Bynder values are not mapped onto, so it was left as it is.', [
                ...self::context($asset, $handle),
                'type' => $type,
            ]);

            return null;
        }

        // A select that allows custom values keeps a value matching no option
        $custom = $type === 'select' && $field->get('taggable') === true;

        // Match each value to an option, noting those with none
        $options = self::options($field->get('options'));
        $matched = [];
        $unmatched = [];
        foreach ($values as $value) {
            $key = self::option($options, $value);
            if ($key === null && $custom) {
                $key = $value;
            }

            if ($key === null) {
                $unmatched[] = $value;
            } elseif (! in_array($key, $matched, true)) {
                $matched[] = $key;
            }
        }

        if ($unmatched !== []) {
            Log::notice('Bynder values match no option of an asset field, so they were not mapped.', [
                ...self::context($asset, $handle),
                'values' => $unmatched,
            ]);
        }

        // Take every match for a field with several values, and the first for one with one
        if ($matched === []) {
            return null;
        }

        return $type === 'checkboxes' || ($type === 'select' && $field->get('multiple') === true) ? $matched : $matched[0];
    }

    /**
     * A field's options as key and label pairs, read from the shapes
     * Statamic's `HasSelectOptions` reads: a list of keys, labels keyed by
     * key, or a list of `key` and `value` pairs.
     *
     * @param  mixed  $configured  The field's `options` setting.
     * @return list<array{string, string}> The options' keys and labels, in order.
     */
    private static function options(mixed $configured): array
    {
        // Pair each option's key with its label, as Statamic does
        $configured = is_array($configured) ? $configured : [];
        $pairs = [];
        if (! array_is_list($configured)) {
            foreach ($configured as $key => $label) {
                $pairs[] = [$key, $label];
            }
        } elseif (! is_array($configured[0] ?? null)) {
            foreach ($configured as $key) {
                $pairs[] = [$key, $key];
            }
        } else {
            foreach ($configured as $item) {
                $pairs[] = is_array($item) ? [$item['key'] ?? null, $item['value'] ?? null] : [null, null];
            }
        }

        // Keep an option with a key, labelled by its key when its label is not text
        $options = [];
        foreach ($pairs as [$key, $label]) {
            if (is_scalar($key)) {
                $options[] = [(string) $key, is_scalar($label) ? (string) $label : (string) $key];
            }
        }

        return $options;
    }

    /**
     * The key of the option a Bynder value names, by its key or label, ignoring case.
     *
     * @param  list<array{string, string}>  $options  The options' keys and labels.
     * @param  string  $value  The Bynder value.
     * @return ?string The option's key, or null when none matches.
     */
    private static function option(array $options, string $value): ?string
    {
        foreach ($options as [$key, $label]) {
            if (strcasecmp($key, $value) === 0 || strcasecmp($label, $value) === 0) {
                return $key;
            }
        }

        return null;
    }

    /**
     * What a notice names: the container, the Bynder id and the field, since
     * the asset's path may change when it is uploaded.
     *
     * @param  Asset  $asset  The asset.
     * @param  string  $handle  The field's handle.
     * @return array{container: string, bynder_id: mixed, field: string} The context.
     */
    private static function context(Asset $asset, string $handle): array
    {
        return [
            'container' => $asset->container()->handle(),
            'bynder_id' => $asset->get(AssetImporter::ID_KEY),
            'field' => $handle,
        ];
    }

    /**
     * Whether a field's value is empty.
     *
     * @param  mixed  $value  The value.
     * @return bool True for null, an empty string and an empty list.
     */
    private static function isEmpty(mixed $value): bool
    {
        return in_array($value, [null, '', []], true);
    }
}
