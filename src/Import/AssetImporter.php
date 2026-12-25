<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Assets\AssetUploader;
use Statamic\Assets\QueryBuilder;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Filesystem\FlysystemAdapter;
use Statamic\Rules\AllowedFile;
use Symfony\Component\Mime\MimeTypes;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\Mapping\AltAndCredit;
use UAMSWeb\Aether\Bynder\Mapping\FieldMapping;
use UAMSWeb\Aether\Bynder\Mapping\MetadataMapper;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * Copies a Bynder asset's file into the configured Statamic asset container
 * (UAMS-Web/aether-bynder#7).
 *
 * The file is saved through Statamic's asset API (`Asset::upload`), so its
 * metadata is written and the upload events fire, and the asset records the
 * Bynder id as `bynder_id`, with the blueprint fields the container's
 * mapping names filled from Bynder's metadata (UAMS-Web/aether-bynder#8).
 * A Bynder asset already imported into the container is returned rather than imported again, and one import of an id
 * runs at a time, held apart by a lock in the default cache store. The file downloads to a temporary file first, so a failed
 * download leaves no asset behind.
 */
final readonly class AssetImporter
{
    /**
     * The asset data key that holds the Bynder id.
     */
    public const string ID_KEY = 'bynder_id';

    /**
     * How long, in seconds, the queued import may run: the five-minute download and the lock waits.
     */
    public const int JOB_TIMEOUT = 540;

    /**
     * How long, in seconds, an import holds its locks at most: a minute longer than
     * the queued import may run, so a run its worker kills leaves no lock behind for long.
     */
    private const int LOCK_TTL = self::JOB_TIMEOUT + 60;

    /**
     * How long, in seconds, a file's download may take, so a large original can finish.
     */
    public const int DOWNLOAD_TIMEOUT = 300;

    /**
     * How many numbered names are tried before a folder counts as full.
     */
    private const int MAX_NAMES = 100;

    /**
     * @param  ImportSource  $source  Describes the file to copy.
     * @param  Configuration  $configuration  The add-on's settings.
     * @param  Http  $http  The HTTP client factory the file downloads through.
     * @param  MetadataMapper  $mapper  Writes the Bynder metadata into the asset's fields.
     * @param  AltAndCredit  $altAndCredit  Fills the alt text and credit, flagging what needs review.
     * @param  ?string  $temporaryDirectory  Where a download is kept until it is saved; the system's temporary directory when null.
     * @param  int  $lockWait  How long, in seconds, an import waits for another import of the same id.
     */
    public function __construct(
        private ImportSource $source,
        private Configuration $configuration,
        private Http $http,
        private MetadataMapper $mapper,
        private AltAndCredit $altAndCredit,
        private ?string $temporaryDirectory = null,
        private int $lockWait = 30,
    ) {}

    /**
     * Import a Bynder asset, or find the one already imported.
     *
     * @param  string  $bynderId  The Bynder asset's id.
     * @return ImportResult The asset, and whether this import created it.
     *
     * @throws ImportFailed When the import cannot be completed; nothing is saved.
     * @throws BynderRequestFailed When Bynder cannot describe the asset; nothing is saved.
     * @throws MissingConfiguration When the connection is not configured; nothing is saved.
     */
    public function import(string $bynderId): ImportResult
    {
        // An id is needed, and a container to save into
        $bynderId = trim($bynderId);
        if ($bynderId === '') {
            throw ImportFailed::emptyId();
        }

        if (trim($bynderId, '.') === '') {
            throw ImportFailed::invalidId($bynderId);
        }

        $container = $this->container();

        // Run one import of an id at a time, so two cannot both create it
        $lock = Cache::lock('aether-bynder.import.'.hash('sha256', $container->handle()."\n".$bynderId), self::LOCK_TTL);
        try {
            $lock->block($this->lockWait);
        } catch (LockTimeoutException) {
            throw ImportFailed::busy($bynderId);
        }

        try {
            return $this->importInto($container, $bynderId);
        } finally {
            $lock->release();
        }
    }

    /**
     * The asset already imported from a Bynder id into a container.
     *
     * @param  AssetContainer  $container  The container.
     * @param  string  $bynderId  The Bynder asset's id.
     * @return ?Asset The asset, or null when none was imported.
     */
    public static function existing(AssetContainer $container, string $bynderId): ?Asset
    {
        /** @var QueryBuilder $query Statamic declares no return type for `queryAssets`. */
        $query = $container->queryAssets();
        $query->where(self::ID_KEY, $bynderId);

        /** @var ?Asset $asset An asset query returns assets. */
        $asset = $query->first();

        return $asset;
    }

    /**
     * Import into a container, holding the id's lock.
     *
     * @param  AssetContainer  $container  The container.
     * @param  string  $bynderId  The Bynder asset's id.
     * @return ImportResult The asset, and whether this import created it.
     *
     * @throws ImportFailed When the import cannot be completed.
     */
    private function importInto(AssetContainer $container, string $bynderId): ImportResult
    {
        // Return the asset already imported
        $existing = self::existing($container, $bynderId);
        if ($existing instanceof Asset) {
            return new ImportResult($existing, false);
        }

        // Download the file before anything is saved, and remove the download whatever happens
        $source = $this->source->describe($bynderId);
        $download = $this->download($bynderId, $source);
        try {
            // Refuse a type Statamic would refuse from a Control Panel upload, giving the file's real type so a source preset applies
            // The file was not uploaded through PHP, so it is marked as a test file; Statamic reads it by path either way
            // @pest-mutate-ignore: TrueToFalse
            $file = new UploadedFile($download, 'bynder.'.$source->extension, new MimeTypes()->guessMimeType($download), null, true);
            if (Validator::make(['file' => $file], ['file' => [new AllowedFile]])->fails()) {
                throw ImportFailed::notAllowed($bynderId, $source->extension);
            }

            // Choose the name and save under the container's lock, so imports of different ids cannot take one name
            $asset = $this->save($container, $bynderId, $source, $file);
        } finally {
            if (is_file($download)) {
                unlink($download);
            }
        }

        return new ImportResult($asset, true);
    }

    /**
     * Save a downloaded file under a free, safe name, recording the Bynder id,
     * holding the container's lock.
     *
     * @param  AssetContainer  $container  The container.
     * @param  string  $bynderId  The Bynder asset's id.
     * @param  SourceFile  $source  The file's description.
     * @param  UploadedFile  $file  The downloaded file.
     * @return Asset The saved asset.
     *
     * @throws ImportFailed When another import holds the container, no name is free, or a listener stops the save.
     */
    private function save(AssetContainer $container, string $bynderId, SourceFile $source, UploadedFile $file): Asset
    {
        $lock = Cache::lock('aether-bynder.import-container.'.hash('sha256', $container->handle()), self::LOCK_TTL);
        try {
            $lock->block($this->lockWait);
        } catch (LockTimeoutException) {
            throw ImportFailed::busy($bynderId);
        }

        try {
            // Save it under a free, safe name, recording the Bynder id
            $path = $this->freePath($container, $bynderId, $source);
            $asset = $container->makeAsset($path);
            $asset->set(self::ID_KEY, $bynderId);

            // Fill the blueprint fields the container's mapping names, leaving the alt text and credit to their own rules, before the one save
            $mapping = array_diff_key(FieldMapping::forContainer($container->handle()), array_flip(AltAndCredit::fields()));
            $this->mapper->apply($asset, $source->metadata, $mapping);
            $this->altAndCredit->apply($asset, $source->metadata);

            // `upload` returns false, though its docblock says the asset, when an `AssetCreating` listener stops it
            $uploaded = $asset->upload($file);
            if ($uploaded !== $asset) {
                throw ImportFailed::refused($bynderId);
            }

            // An `AssetSaving` listener stops the save after the file is written, so remove the file it leaves
            if (! self::existing($container, $bynderId) instanceof Asset) {
                self::disk($container)->delete($path);

                throw ImportFailed::refused($bynderId);
            }

            return $asset;
        } finally {
            $lock->release();
        }
    }

    /**
     * The configured asset container.
     *
     * @return AssetContainer The container.
     *
     * @throws ImportFailed When none is set, or the one named does not exist.
     */
    private function container(): AssetContainer
    {
        $handle = $this->configuration->value('container');
        $container = $handle === null ? null : AssetContainers::find($handle);
        if (! $container instanceof AssetContainer) {
            throw ImportFailed::noContainer($handle);
        }

        return $container;
    }

    /**
     * Download a source file to a temporary file.
     *
     * @param  string  $bynderId  The Bynder asset's id, for the error.
     * @param  SourceFile  $source  The file.
     * @return string The temporary file's path.
     *
     * @throws ImportFailed When the download fails; the temporary file is removed.
     */
    private function download(string $bynderId, SourceFile $source): string
    {
        // Stream the file to disk rather than holding it in memory, allowing a large original time to finish
        // `tempnam` returns false only when no temporary file can be made, which the download then reports
        // @pest-mutate-ignore: RemoveStringCast
        $path = (string) tempnam($this->temporaryDirectory ?? sys_get_temp_dir(), 'bynder-import-');
        $response = null;
        try {
            $response = $this->http->timeout(self::DOWNLOAD_TIMEOUT)->sink($path)->get($source->url);
        } catch (ConnectionException $connectionException) {
            // Log the cause, without the signed URL
            Log::warning('The file of a Bynder asset could not be downloaded.', [
                'bynder_id' => $bynderId,
                'host' => parse_url($source->url, PHP_URL_HOST),
                'error' => preg_replace('~https?://\S+~', '[url]', $connectionException->getMessage()),
            ]);
        } finally {
            // Keep the file only when the download succeeded
            if ($response?->successful() !== true && is_file($path)) {
                unlink($path);
            }
        }

        if ($response?->successful() !== true) {
            throw ImportFailed::download($bynderId, $response?->status());
        }

        return $path;
    }

    /**
     * A path in the configured folder that no file holds yet, named after the
     * asset (or its id, or `bynder-asset`, when the name gives nothing usable)
     * and numbered from 2 when the name is taken.
     *
     * @param  AssetContainer  $container  The container.
     * @param  string  $bynderId  The Bynder asset's id, named when the asset's name gives nothing usable.
     * @param  SourceFile  $source  The file.
     * @return string The path, relative to the container.
     *
     * @throws ImportFailed When every numbered name is taken.
     */
    private function freePath(AssetContainer $container, string $bynderId, SourceFile $source): string
    {
        // Make the folder and the name safe, falling back to the id for a name with nothing usable
        /** @var string $safe Statamic declares no return type for `getSafePath`, which returns a string. */
        $safe = AssetUploader::getSafePath($this->configuration->value('folder') ?? '');
        $folder = implode('/', array_filter(explode('/', $safe), static fn (string $segment): bool => trim($segment, '.') !== ''));
        $prefix = $folder === '' ? '' : $folder.'/';
        $name = Str::slug(pathinfo($source->name, PATHINFO_FILENAME));
        if ($name === '') {
            $name = Str::slug($bynderId);
        }

        if ($name === '') {
            $name = 'bynder-asset';
        }

        // Try the name, then numbered names, until one is free
        $disk = self::disk($container);
        foreach (range(1, self::MAX_NAMES) as $number) {
            $path = $prefix.$name.($number === 1 ? '' : '-'.$number).'.'.$source->extension;
            if (! $disk->exists($path)) {
                return $path;
            }
        }

        throw ImportFailed::noFreeName($bynderId);
    }

    /**
     * A container's disk.
     *
     * @param  AssetContainer  $container  The container.
     * @return FlysystemAdapter The disk.
     */
    private static function disk(AssetContainer $container): FlysystemAdapter
    {
        /** @var FlysystemAdapter $disk Statamic's fluent getter declares no return type; a saved container always has a disk. */
        $disk = $container->disk();

        return $disk;
    }
}
