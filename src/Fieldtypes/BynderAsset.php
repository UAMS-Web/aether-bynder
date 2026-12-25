<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Fieldtypes;

use Statamic\Assets\Asset;
use Statamic\Facades\Asset as Assets;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldtype;
use UAMSWeb\Aether\Bynder\Http\Controllers\BrowserController;

/**
 * A field that chooses assets from Bynder (UAMS-Web/aether-bynder#10).
 *
 * The editor opens the Bynder browser from the field; each asset chosen is
 * imported (or the asset already imported is reused), and the field stores
 * the Statamic asset's id, so a template reads an ordinary asset. With
 * `max_files` set to 1 the field holds one id, and its augmented value is the
 * asset; otherwise it holds a list of at most `max_files` ids, and its
 * augmented value is the list of assets. An id whose asset no longer exists
 * is left out of the augmented value.
 *
 * Choosing an asset uses the Bynder utility's import routes, so an editor
 * needs the `access bynder utility` permission and permission to upload to
 * the import container.
 */
final class BynderAsset extends Fieldtype
{
    /**
     * The field's handle in a blueprint.
     *
     * @var string
     */
    protected static $handle = 'bynder_asset';

    /**
     * The field's title in the fieldtype picker.
     *
     * @var string
     */
    protected static $title = 'Bynder Asset';

    // A property default runs as the class loads, so coverage credits no test with it, though `BynderAssetTest` asserts the categories
    // @pest-mutate-ignore: RemoveArrayItem
    /**
     * Where the fieldtype picker lists it.
     *
     * @var list<string>
     */
    protected $categories = ['media', 'relationship'];

    /**
     * The fieldtype picker's icon.
     *
     * @var string
     */
    protected $icon = 'assets';

    /**
     * Whether the field holds one asset.
     *
     * @return bool True when `max_files` is 1.
     */
    public function single(): bool
    {
        return $this->max() === 1;
    }

    /**
     * The most assets the field holds.
     *
     * @return ?int The maximum, or null for no limit.
     */
    public function max(): ?int
    {
        $max = $this->config('max_files');
        $max = is_numeric($max) ? (int) $max : null;

        return $max !== null && $max > 0 ? $max : null;
    }

    /**
     * The stored value as the field's component reads it: a list of asset ids.
     *
     * @param  mixed  $data  The stored value.
     * @return list<string> The ids.
     */
    #[\Override]
    public function preProcess($data): array
    {
        return self::ids($data);
    }

    /**
     * The submitted value as it is stored: one id, or null, for a field that
     * holds one asset, and otherwise a list of at most `max_files` ids.
     *
     * @param  mixed  $data  The submitted value.
     * @return string|list<string>|null The value to store.
     */
    #[\Override]
    public function process($data): string|array|null
    {
        $ids = self::ids($data);
        if ($this->single()) {
            return $ids[0] ?? null;
        }

        $max = $this->max();

        return $max === null ? $ids : array_slice($ids, 0, $max);
    }

    /**
     * What the field's component needs: the assets it holds, for their
     * previews, and the Bynder browser's and the import's routes.
     *
     * @return array{assets: list<array{id: string, basename: string, isImage: bool, thumbnail: ?string}>, searchUrl: string, importUrl: string, types: list<string>, pollInterval: int} The field's metadata.
     */
    #[\Override]
    public function preload(): array
    {
        $assets = [];
        $field = $this->field();
        foreach (self::ids($field instanceof Field ? $field->value() : null) as $id) {
            $asset = Assets::find($id);
            if ($asset instanceof Asset) {
                $assets[] = self::preview($asset);
            }
        }

        return [
            'assets' => $assets,
            'searchUrl' => self::route('utilities.bynder.media'),
            'importUrl' => self::route('utilities.bynder.imports.store'),
            'types' => BrowserController::TYPES,
            'pollInterval' => 1000,
        ];
    }

    /**
     * The value a template reads: the asset, or null, for a field that holds
     * one asset, and otherwise the list of assets.
     *
     * @param  mixed  $value  The stored value.
     * @return Asset|list<Asset>|null The asset or assets that still exist.
     */
    #[\Override]
    public function augment($value): Asset|array|null
    {
        $assets = [];
        foreach (self::ids($value) as $id) {
            $asset = Assets::find($id);
            if ($asset instanceof Asset) {
                $assets[] = $asset;
            }
        }

        return $this->single() ? $assets[0] ?? null : $assets;
    }

    /**
     * What a preview of an asset needs.
     *
     * @param  Asset  $asset  The asset.
     * @return array{id: string, basename: string, isImage: bool, thumbnail: ?string} The preview.
     */
    public static function preview(Asset $asset): array
    {
        $isImage = $asset->isImage() === true;
        $thumbnail = $isImage ? $asset->thumbnailUrl('small') : null;
        /** @var string $id An asset's id is its container's handle and its path. */
        $id = $asset->id();

        return [
            'id' => $id,
            'basename' => $asset->basename(),
            'isImage' => $isImage,
            'thumbnail' => is_string($thumbnail) ? $thumbnail : null,
        ];
    }

    /**
     * The fieldtype's settings, shown when it is added to a blueprint.
     *
     * @return array<string, array<string, mixed>> The settings.
     */
    #[\Override]
    protected function configFieldItems(): array
    {
        return [
            'max_files' => [
                'display' => __('Max Files'),
                'instructions' => __('The most assets the field holds. Set 1 for a field that holds one asset; leave empty for no limit.'),
                'type' => 'integer',
                'min' => 1,
            ],
        ];
    }

    /**
     * A Control Panel route's URL.
     *
     * @param  string  $name  The route's name.
     * @return string The URL.
     */
    private static function route(string $name): string
    {
        /** @var string $url `cp_route` returns the URL Laravel's `route` builds. */
        $url = cp_route($name);

        return $url;
    }

    /**
     * The asset ids in a stored or submitted value, without blanks or repeats.
     *
     * @param  mixed  $data  The value: one id, a list of ids, or nothing.
     * @return list<string> The ids, in order.
     */
    private static function ids(mixed $data): array
    {
        $ids = [];
        foreach (is_array($data) ? $data : [$data] as $id) {
            if (is_string($id) && $id !== '' && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
