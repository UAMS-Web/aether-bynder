<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use Illuminate\Contracts\Cache\Repository as Cache;
use UAMSWeb\Aether\Bynder\Fieldtypes\BynderAsset;

/**
 * The state of each queued import, kept in the cache store for a day so the
 * Control Panel can report it: `queued`, `running`, `imported` or `failed`.
 */
final readonly class ImportStatuses
{
    /**
     * How long, in seconds, a status is kept.
     */
    private const int TTL = 86400;

    /**
     * @param  Cache  $cache  The cache store that holds the statuses.
     */
    public function __construct(private Cache $cache) {}

    /**
     * Record an import as waiting for the queue.
     *
     * @param  string  $importId  The import's id.
     * @param  string  $bynderId  The Bynder asset's id.
     */
    public function queued(string $importId, string $bynderId): void
    {
        $this->put($importId, ['state' => 'queued', 'bynderId' => $bynderId]);
    }

    /**
     * Record an import as running.
     *
     * @param  string  $importId  The import's id.
     * @param  string  $bynderId  The Bynder asset's id.
     */
    public function running(string $importId, string $bynderId): void
    {
        $this->put($importId, ['state' => 'running', 'bynderId' => $bynderId]);
    }

    /**
     * Record an import as done, with the asset it produced and what a
     * preview of it needs, as the Bynder asset field shows it.
     *
     * @param  string  $importId  The import's id.
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  ImportResult  $result  The asset, and whether the import created it.
     */
    public function imported(string $importId, string $bynderId, ImportResult $result): void
    {
        $this->put($importId, [
            'state' => 'imported',
            'bynderId' => $bynderId,
            'assetId' => $result->asset->id(),
            'path' => $result->asset->path(),
            'url' => $result->asset->url(),
            'created' => $result->created,
            'preview' => BynderAsset::preview($result->asset),
        ]);
    }

    /**
     * Record an import as failed, with a message for an editor.
     *
     * @param  string  $importId  The import's id.
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  string  $message  What went wrong.
     */
    public function failed(string $importId, string $bynderId, string $message): void
    {
        $this->put($importId, ['state' => 'failed', 'bynderId' => $bynderId, 'message' => $message]);
    }

    /**
     * An import's status.
     *
     * @param  string  $importId  The import's id.
     * @return ?array<string, mixed> The status, or null when none is kept.
     */
    public function get(string $importId): ?array
    {
        $status = $this->cache->get($this->key($importId));
        if (! is_array($status)) {
            return null;
        }

        /** @var array<string, mixed> $status Only `put` writes under this key. */
        return $status;
    }

    /**
     * Keep a status.
     *
     * @param  string  $importId  The import's id.
     * @param  array<string, mixed>  $status  The status.
     */
    private function put(string $importId, array $status): void
    {
        $this->cache->put($this->key($importId), $status, self::TTL);
    }

    /**
     * The cache key of an import's status.
     *
     * @param  string  $importId  The import's id.
     * @return string The key.
     */
    private function key(string $importId): string
    {
        return 'aether-bynder.import-status.'.$importId;
    }
}
