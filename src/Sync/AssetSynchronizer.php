<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Sync;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Assets\QueryBuilder;
use Statamic\Facades\AssetContainer as AssetContainers;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\NotFound;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Import\BynderSource;
use UAMSWeb\Aether\Bynder\Import\ImportFailed;
use UAMSWeb\Aether\Bynder\Mapping\AltAndCredit;
use UAMSWeb\Aether\Bynder\Mapping\BynderMetadata;
use UAMSWeb\Aether\Bynder\Mapping\FieldMapping;
use UAMSWeb\Aether\Bynder\Mapping\MetadataMapper;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * Brings an imported asset up to date with its Bynder record
 * (UAMS-Web/aether-bynder#12).
 *
 * The asset's Bynder record is fetched, and when its modification date
 * differs from the one recorded at the last sync, the container's mapping is
 * written again through `MetadataMapper`, so a value an editor entered or
 * cleared is kept, and the alt text and credit are filled by their own
 * rules through `AltAndCredit`, as an import fills them. Before that, when
 * the file Bynder serves no longer matches the fingerprint recorded at import
 * (`BynderSource::fingerprint`), the new file is brought in under the same
 * path through `AssetImporter::replaceFile`, and the result is `replaced`
 * (UAMS-Web/aether-bynder#53); when it cannot be, the old file and fields
 * are kept and the result is `failed`. An asset imported before fingerprints
 * were recorded takes the current one without a download. An asset Bynder no
 * longer has is recorded as `withdrawn` and one Bynder has archived as
 * `archived`; neither is deleted. The record
 * is kept under `bynder_sync` in the asset's data: when it was synced, the
 * Bynder modification date it was synced to, and the result. The asset is
 * saved only when the record changes, so a second run over unchanged assets
 * writes nothing.
 */
final readonly class AssetSynchronizer
{
    /**
     * The asset data key holding the last sync's record.
     */
    public const string RECORD_KEY = 'bynder_sync';

    /**
     * The results of a sync.
     */
    public const array RESULTS = ['updated', 'replaced', 'unchanged', 'withdrawn', 'archived', 'failed'];

    /**
     * @param  Client  $client  The Bynder API client.
     * @param  MetadataMapper  $mapper  Writes the Bynder metadata into the asset's fields.
     * @param  AltAndCredit  $altAndCredit  Fills the alt text and credit, flagging what needs review.
     * @param  AssetImporter  $importer  Downloads a file Bynder replaced, through the import's checks.
     * @param  Configuration  $configuration  The add-on's settings, for the derivative an import takes.
     */
    public function __construct(
        private Client $client,
        private MetadataMapper $mapper,
        private AltAndCredit $altAndCredit,
        private AssetImporter $importer,
        private Configuration $configuration,
    ) {}

    /**
     * Sync one imported asset.
     *
     * @param  Asset  $asset  The asset, which carries a Bynder id.
     * @param  bool  $force  Whether to write the mapping even when Bynder's modification date is unchanged.
     * @return string The result, one of `RESULTS`.
     *
     * @throws MissingConfiguration When the connection is not configured.
     */
    public function sync(Asset $asset, bool $force = false): string
    {
        $bynderId = $asset->get(AssetImporter::ID_KEY);
        $record = self::record($asset);

        // Fetch the Bynder record, recording an asset Bynder no longer has, and a failure, without deleting anything
        try {
            if (! is_string($bynderId)) {
                throw new InvalidArgumentException('The asset carries no Bynder id.');
            }

            $media = $this->client->media($bynderId);
        } catch (NotFound) {
            return $this->finish($asset, $record, 'withdrawn', $record['modified']);
        } catch (BynderRequestFailed|InvalidArgumentException $exception) {
            Log::warning('A Bynder asset could not be synced.', [
                'container' => $asset->container()->handle(),
                'path' => $asset->path(),
                'bynder_id' => $bynderId,
                'reason' => $exception->getMessage(),
            ]);

            return $this->finish($asset, $record, 'failed', $record['modified']);
        }

        // Record an archived asset, leaving its fields as they are
        if ($media->archived) {
            return $this->finish($asset, $record, 'archived', $media->dateModified);
        }

        // Leave an asset alone when Bynder has not changed it since it was last brought up to date
        $current = in_array($record['result'], ['updated', 'replaced'], true) && $record['modified'] !== null && $record['modified'] === $media->dateModified;
        if ($current && ! $force) {
            return 'unchanged';
        }

        // Bring in a file Bynder replaced, before anything else is written; when it cannot be, keep the old file and write nothing
        $fingerprint = BynderSource::fingerprint($media, $this->configuration->value('derivative'));
        $recorded = $asset->get(AssetImporter::FILE_KEY);
        // A fingerprint of another kind (`item:`, `size:` or `url:`) means BYNDER_DERIVATIVE changed, or Bynder began or stopped listing file versions, not that the file changed, so it is taken as it is
        $comparable = $fingerprint !== null && is_string($recorded) && strstr($recorded, ':', true) === strstr($fingerprint, ':', true);
        $replaced = $comparable && $recorded !== $fingerprint;
        if ($replaced) {
            try {
                $this->importer->replaceFile($asset, $bynderId);
            } catch (ImportFailed|BynderRequestFailed $exception) {
                Log::warning('The new file of a Bynder asset could not be brought in; the old file is kept.', [
                    'container' => $asset->container()->handle(),
                    'path' => $asset->path(),
                    'bynder_id' => $bynderId,
                    'reason' => $exception->getMessage(),
                ]);

                return $this->finish($asset, $record, 'failed', $record['modified']);
            }
        } elseif ($fingerprint !== null && ! $comparable) {
            // An asset imported before fingerprints were recorded, or under another derivative setting, takes the current one, downloading nothing
            $asset->set(AssetImporter::FILE_KEY, $fingerprint);
        }

        // Write the mapping again, keeping what an editor changed and leaving the alt text and credit to their own rules, as an import does
        $metadata = BynderMetadata::fromMedia($media);
        $mapping = array_diff_key(FieldMapping::forContainer($asset->container()->handle()), array_flip(AltAndCredit::fields()));
        $this->mapper->apply($asset, $metadata, $mapping);
        $this->altAndCredit->apply($asset, $metadata);

        return $this->finish($asset, $record, $replaced ? 'replaced' : 'updated', $media->dateModified, true);
    }

    /**
     * The imported assets, in every container, with a Bynder id among those given.
     *
     * @param  list<string>  $bynderIds  The Bynder ids to keep, or none for every imported asset.
     * @return list<Asset> The assets, by container and path.
     */
    public static function imported(array $bynderIds = []): array
    {
        $assets = [];

        /** @var iterable<AssetContainer> $containers The container repository returns containers. */
        $containers = AssetContainers::all();
        foreach ($containers as $container) {
            /** @var QueryBuilder $query Statamic declares no return type for `queryAssets`. */
            $query = $container->queryAssets();
            $query->whereNotNull(AssetImporter::ID_KEY);
            if ($bynderIds !== []) {
                $query->whereIn(AssetImporter::ID_KEY, $bynderIds);
            }

            $query->orderBy('path');

            /** @var iterable<Asset> $found An asset query returns a collection of assets. */
            $found = $query->get();
            foreach ($found as $asset) {
                $assets[] = $asset;
            }
        }

        return $assets;
    }

    /**
     * An asset's last sync record.
     *
     * @param  Asset  $asset  The asset.
     * @return array{synced_at: ?string, modified: ?string, result: ?string} The record, with nulls for what was never recorded.
     */
    public static function record(Asset $asset): array
    {
        $stored = $asset->get(self::RECORD_KEY);
        $stored = is_array($stored) ? $stored : [];

        $read = static fn (string $key): ?string => is_string($stored[$key] ?? null) ? $stored[$key] : null;
        $result = $read('result');

        return [
            'synced_at' => $read('synced_at'),
            'modified' => $read('modified'),
            'result' => in_array($result, self::RESULTS, true) ? $result : null,
        ];
    }

    /**
     * Record a sync's result, saving the asset when the record or its fields changed.
     *
     * @param  Asset  $asset  The asset.
     * @param  array{synced_at: ?string, modified: ?string, result: ?string}  $record  The record before this sync.
     * @param  string  $result  The result.
     * @param  ?string  $modified  The Bynder modification date the asset now reflects.
     * @param  bool  $written  Whether the asset's fields were written.
     * @return string The result.
     */
    private function finish(Asset $asset, array $record, string $result, ?string $modified, bool $written = false): string
    {
        // Save nothing when a run finds the same state the last one recorded
        if (! $written && $record['result'] === $result && $record['modified'] === $modified) {
            return $result;
        }

        $asset->set(self::RECORD_KEY, [
            'synced_at' => Date::now()->toIso8601String(),
            'modified' => $modified,
            'result' => $result,
        ]);
        $asset->save();

        return $result;
    }
}
