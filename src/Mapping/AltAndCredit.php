<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Mapping;

use Illuminate\Support\Facades\Log;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Assets\QueryBuilder;
use Statamic\Events\AssetSaving;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Fields\Field;

/**
 * Fills an asset's alt text and credit from Bynder by explicit rules, and
 * flags each for review when it was not filled from a source written for it
 * (UAMS-Web/aether-bynder#9).
 *
 * Each of `aether-bynder.alt` and `aether-bynder.credit` names the field it
 * fills, a `source` and a `fallback`, each a source as `mapping` names them,
 * or null. A value from `source` is taken as finished. A value from
 * `fallback`, such as the description standing in for alt text, is written
 * and flagged for review, and a field neither fills is left empty and
 * flagged. A rule set to null is off: the field is left to `mapping`, and
 * never flagged. Values are written through `MetadataMapper`, so a value an
 * editor has entered or cleared is kept, and its flag left as it is.
 *
 * The flags are kept in the asset's data under `bynder_review`, a list of
 * `alt` and `credit`, and mirrored to the toggle `review_field` names when
 * the asset's blueprint has it. A flag clears when the asset is saved with
 * the field holding a value other than the one the add-on wrote.
 */
final readonly class AltAndCredit
{
    /**
     * The asset data key that lists the values needing review.
     */
    public const string REVIEW_KEY = 'bynder_review';

    /**
     * The values these rules fill, in the order they are listed.
     */
    public const array KINDS = ['alt', 'credit'];

    /**
     * @param  MetadataMapper  $mapper  Writes a value, keeping one an editor has entered.
     */
    public function __construct(private MetadataMapper $mapper) {}

    /**
     * The rules that are on, keyed by kind.
     *
     * @return array<string, array{field: string, source: ?string, fallback: ?string}> The rules.
     */
    public static function rules(): array
    {
        $rules = [];
        foreach (self::KINDS as $kind) {
            $rule = self::rule($kind, config("aether-bynder.{$kind}"));
            if ($rule !== null) {
                $rules[$kind] = $rule;
            }
        }

        return $rules;
    }

    /**
     * The field handles the rules that are on fill, which `mapping` then leaves alone.
     *
     * @return list<string> The handles.
     */
    public static function fields(): array
    {
        return array_values(array_map(static fn (array $rule): string => $rule['field'], self::rules()));
    }

    /**
     * Fill the alt text and credit of an asset, and flag what needs review.
     * The asset is not saved here.
     *
     * @param  Asset  $asset  The asset, saved or not.
     * @param  array<string, list<string>>  $metadata  Bynder values keyed by source, as `BynderMetadata` gives them.
     */
    public function apply(Asset $asset, array $metadata): void
    {
        $review = self::review($asset);
        foreach (self::rules() as $kind => $rule) {
            // Fill only a field the blueprint has
            $field = $asset->blueprint()->field($rule['field']);
            if (! $field instanceof Field) {
                continue;
            }

            // Write from the source written for it, or else from the fallback
            $fromSource = $rule['source'] !== null && ($metadata[$rule['source']] ?? []) !== [];
            $chosen = $fromSource ? $rule['source'] : $rule['fallback'];
            $written = $chosen !== null && $this->mapper->apply($asset, $metadata, [$rule['field'] => $chosen]) !== [];

            // Flag a fallback value, and an empty field nothing filled; clear the flag of a finished value
            if ($written) {
                $review = $fromSource ? array_diff($review, [$kind]) : [...$review, $kind];
            } elseif (self::isEmpty($asset->get($rule['field']))) {
                $review[] = $kind;
            }
        }

        self::flag($asset, $review);
    }

    /**
     * Clear the flag of each value an editor has replaced, as an asset is saved.
     *
     * @param  AssetSaving  $event  The save.
     */
    public static function whenSaving(AssetSaving $event): void
    {
        // Leave anything but an asset, and an asset nothing flagged, alone
        $asset = $event->asset;
        if (! $asset instanceof Asset) {
            return;
        }

        $review = self::review($asset);
        if ($review === []) {
            return;
        }

        // Clear a flag whose field now holds a value other than the one the add-on wrote
        $recorded = $asset->get(MetadataMapper::MAPPED_KEY);
        $mapped = is_array($recorded) ? $recorded : [];
        $rules = self::rules();
        foreach ($review as $kind) {
            $field = $rules[$kind]['field'] ?? null;
            $value = $field === null ? null : $asset->get($field);
            if ($field !== null && ! self::isEmpty($value) && $value !== ($mapped[$field] ?? null)) {
                $review = array_diff($review, [$kind]);
            }
        }

        self::flag($asset, $review);
    }

    /**
     * The imported assets that need review, in every container, with the values each needs.
     *
     * @return list<array{asset: Asset, review: list<string>}> The assets, by container and path.
     */
    public static function pending(): array
    {
        $pending = [];

        /** @var iterable<AssetContainer> $containers The container repository returns containers. */
        $containers = AssetContainers::all();
        foreach ($containers as $container) {
            /** @var QueryBuilder $query Statamic declares no return type for `queryAssets`. */
            $query = $container->queryAssets();

            // The Stache already returns a container's assets in path order, so no test can tell this call from its absence; it states the order for other drivers
            // @pest-mutate-ignore: RemoveMethodCall
            $query->orderBy('path');

            /** @var iterable<Asset> $assets An asset query returns a collection of assets. */
            $assets = $query->get();
            foreach ($assets as $asset) {
                $review = self::review($asset);
                if ($review !== []) {
                    $pending[] = ['asset' => $asset, 'review' => $review];
                }
            }
        }

        return $pending;
    }

    /**
     * The values an asset's data lists as needing review.
     *
     * @param  Asset  $asset  The asset.
     * @return list<string> The kinds, in the order of `KINDS`.
     */
    public static function review(Asset $asset): array
    {
        $listed = $asset->get(self::REVIEW_KEY);

        return array_values(array_intersect(self::KINDS, is_array($listed) ? array_filter($listed, is_string(...)) : []));
    }

    /**
     * Record the values needing review, and mirror whether any does to the review toggle.
     *
     * @param  Asset  $asset  The asset.
     * @param  array<string>  $review  The kinds needing review.
     */
    private static function flag(Asset $asset, array $review): void
    {
        // Keep the list in order and without repeats, and drop the key when nothing needs review
        $review = array_values(array_intersect(self::KINDS, $review));
        if ($review === []) {
            $asset->remove(self::REVIEW_KEY);
        } else {
            $asset->set(self::REVIEW_KEY, $review);
        }

        // Mirror to the blueprint's review toggle, where it has one
        $toggle = config('aether-bynder.review_field');
        if (is_string($toggle) && $asset->blueprint()->field($toggle) instanceof Field) {
            $asset->set($toggle, $review !== []);
        }
    }

    /**
     * A configured rule, or null when it is off or not usable, which is logged.
     *
     * @param  string  $kind  `alt` or `credit`.
     * @param  mixed  $configured  The setting.
     * @return ?array{field: string, source: ?string, fallback: ?string} The rule.
     */
    private static function rule(string $kind, mixed $configured): ?array
    {
        if ($configured === null) {
            return null;
        }

        // Read the field, and each source, which is null or one `mapping` knows
        $field = is_array($configured) ? $configured['field'] ?? null : null;
        $source = is_array($configured) ? $configured['source'] ?? null : null;
        $fallback = is_array($configured) ? $configured['fallback'] ?? null : null;
        if (is_string($field) && $field !== '' && self::isSourceOrNull($source) && self::isSourceOrNull($fallback)) {
            return ['field' => $field, 'source' => $source, 'fallback' => $fallback];
        }

        Log::warning('A Bynder alt text or credit setting is not a field with known sources, so it was ignored.', [
            'setting' => "aether-bynder.{$kind}",
        ]);

        return null;
    }

    /**
     * Whether a value is null or a source `mapping` knows.
     *
     * @param  mixed  $source  The value.
     * @return bool True for null or a known source.
     *
     * @phpstan-assert-if-true ?string $source
     */
    private static function isSourceOrNull(mixed $source): bool
    {
        return $source === null || (is_string($source) && FieldMapping::isSource($source));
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
