<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;

/**
 * One Bynder asset, normalized from the API's media fields.
 */
final readonly class Media
{
    /**
     * @param  string  $id  The asset id.
     * @param  string  $name  The asset's name.
     * @param  string  $type  Its type: `image`, `document`, `audio`, `video` or `3d`.
     * @param  ?string  $description  Its description, if any.
     * @param  array<string, string>  $thumbnails  Thumbnail URLs keyed by size, such as `mini`, `thul` and `webimage`.
     * @param  list<string>  $tags  Its tags.
     * @param  array<string, list<string>>  $metaproperties  Metaproperty values keyed by metaproperty name, from the `property_<name>` fields.
     * @param  ?string  $copyright  Its copyright line, if any.
     * @param  bool  $limited  Whether its usage is limited.
     * @param  ?string  $limitedDate  The date its limited usage starts, if Bynder sends one.
     * @param  bool  $watermarked  Whether it is watermarked.
     * @param  bool  $isPublic  Whether it is public.
     * @param  bool  $archived  Whether it is archived.
     * @param  ?string  $dateCreated  When it was created, as Bynder gives it.
     * @param  ?string  $dateModified  When it was last modified, as Bynder gives it.
     * @param  ?int  $width  Its width in pixels, if Bynder sends one.
     * @param  ?int  $height  Its height in pixels, if Bynder sends one.
     * @param  ?int  $fileSize  The size in bytes of its original file, if Bynder sends one.
     * @param  ?string  $originalItem  The id of the active original among its file versions (`mediaItems`), if Bynder sends one; a new upload gets a new id.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public ?string $description,
        public array $thumbnails,
        public array $tags,
        public array $metaproperties,
        public ?string $copyright,
        public bool $limited,
        public ?string $limitedDate,
        public bool $watermarked,
        public bool $isPublic,
        public bool $archived,
        public ?string $dateCreated,
        public ?string $dateModified,
        public ?int $width,
        public ?int $height,
        public ?int $fileSize = null,
        public ?string $originalItem = null,
    ) {}

    /**
     * Normalize one media item from a decoded answer.
     *
     * @param  array<array-key, mixed>  $data  The media item.
     * @param  string  $path  The API path it came from, for the error message.
     * @return self The asset.
     *
     * @throws BynderRequestFailed When the item has no id.
     */
    public static function fromArray(array $data, string $path): self
    {
        // An asset without an id cannot be fetched or imported later
        $id = Read::string($data, 'id');
        if ($id === null) {
            throw BynderRequestFailed::unreadable($path, 'a media id');
        }

        return new self(
            id: $id,
            name: Read::string($data, 'name') ?? $id,
            type: Read::string($data, 'type') ?? '',
            description: Read::string($data, 'description'),
            thumbnails: self::thumbnails($data),
            tags: Read::strings($data, 'tags'),
            metaproperties: self::metaproperties($data),
            copyright: Read::string($data, 'copyright'),
            limited: Read::flag($data, 'limited'),
            limitedDate: Read::string($data, 'limitedDate'),
            watermarked: Read::flag($data, 'watermarked'),
            isPublic: Read::flag($data, 'isPublic'),
            archived: Read::flag($data, 'archive'),
            dateCreated: Read::string($data, 'dateCreated'),
            dateModified: Read::string($data, 'dateModified'),
            width: Read::positiveInt($data, 'width'),
            height: Read::positiveInt($data, 'height'),
            fileSize: Read::positiveInt($data, 'fileSize'),
            originalItem: self::originalItem($data),
        );
    }

    /**
     * The thumbnail URLs, keyed by size.
     *
     * @param  array<array-key, mixed>  $data  The media item.
     * @return array<string, string> The URLs that are strings.
     */
    private static function thumbnails(array $data): array
    {
        // Keep each size whose URL is a string
        $thumbnails = [];
        $sizes = $data['thumbnails'] ?? null;
        if (is_array($sizes)) {
            foreach ($sizes as $size => $url) {
                if (is_string($size) && is_string($url) && $url !== '') {
                    $thumbnails[$size] = $url;
                }
            }
        }

        return $thumbnails;
    }

    /**
     * The id of the active original among an asset's file versions, which
     * Bynder lists under `mediaItems` when asked with `versions=1`.
     *
     * @param  array<array-key, mixed>  $data  The media item.
     * @return ?string The id, or null when Bynder lists no active original.
     */
    private static function originalItem(array $data): ?string
    {
        // Take the first entry that is the original and the active version
        $items = $data['mediaItems'] ?? null;
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && Read::string($item, 'type') === 'original' && Read::flag($item, 'active')) {
                return Read::string($item, 'id');
            }
        }

        return null;
    }

    /**
     * The metaproperty values, from each `property_<name>` field.
     *
     * @param  array<array-key, mixed>  $data  The media item.
     * @return array<string, list<string>> The values keyed by metaproperty name; a field with no value is left out.
     */
    private static function metaproperties(array $data): array
    {
        // Collect every field named for a metaproperty
        $metaproperties = [];
        foreach (array_keys($data) as $key) {
            if (! is_string($key) || ! str_starts_with($key, 'property_')) {
                continue;
            }

            // Keep the metaproperty when it holds a value
            $values = Read::strings($data, $key);
            if ($values !== []) {
                $metaproperties[substr($key, strlen('property_'))] = $values;
            }
        }

        return $metaproperties;
    }
}
