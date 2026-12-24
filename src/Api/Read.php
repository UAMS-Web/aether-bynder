<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

/**
 * Typed reads from a decoded Bynder answer, which holds mixed values.
 *
 * Each read returns the value only when it has the expected type, so a field
 * Bynder leaves out or sends in another form reads as absent rather than as a
 * wrong value.
 */
final class Read
{
    /**
     * A non-blank string, or a number given as one, under a key.
     *
     * @param  array<array-key, mixed>  $data  The decoded answer.
     * @param  string  $key  The field.
     * @return ?string The value, or null when absent, blank or not scalar text.
     */
    public static function string(array $data, string $key): ?string
    {
        // Accept a string, or an integer id Bynder may send as a number
        $value = $data[$key] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * A flag under a key, read from a boolean or Bynder's 0 and 1.
     *
     * @param  array<array-key, mixed>  $data  The decoded answer.
     * @param  string  $key  The field.
     * @return bool True only for `true`, `1` or `"1"`.
     */
    public static function flag(array $data, string $key): bool
    {
        return in_array($data[$key] ?? null, [true, 1, '1'], true);
    }

    /**
     * The non-blank strings of a list under a key, or a single string as a list of one.
     *
     * @param  array<array-key, mixed>  $data  The decoded answer.
     * @param  string  $key  The field.
     * @return list<string> The strings, in order; empty when absent.
     */
    public static function strings(array $data, string $key): array
    {
        // Treat a single string as a list of one
        $value = $data[$key] ?? null;
        $items = is_array($value) ? $value : [$value];

        // Keep the non-blank strings
        $strings = [];
        foreach ($items as $item) {
            if (is_string($item) && trim($item) !== '') {
                $strings[] = $item;
            }
        }

        return $strings;
    }

    /**
     * A whole number above zero, such as a width or a height in pixels.
     *
     * @param  array<array-key, mixed>  $data  The decoded answer.
     * @param  string  $key  The field.
     * @return ?int The number, from an integer or a string of digits; null when absent, zero or not a whole number.
     */
    public static function positiveInt(array $data, string $key): ?int
    {
        // Accept an integer, or a string of digits
        $value = $data[$key] ?? null;
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }
}
