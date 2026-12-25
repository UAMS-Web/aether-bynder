<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Assets\AssetUploader;
use Statamic\Assets\QueryBuilder;
use Statamic\Assets\ReplacementFile;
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
 * download leaves no asset behind. The download, and each redirect it follows, reaches only a public address: its host is
 * resolved, refused when any address it resolves to is loopback, private, link-local or reserved, and the request is pinned
 * to the address checked (UAMS-Web/aether-bynder#36).
 */
final readonly class AssetImporter
{
    /**
     * The asset data key that holds the Bynder id.
     */
    public const string ID_KEY = 'bynder_id';

    /**
     * The asset data key that holds the fingerprint of the file imported, so a sync can tell when Bynder replaced it.
     */
    public const string FILE_KEY = 'bynder_file';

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
     * How many redirects a download follows, as Laravel's HTTP client does by default.
     */
    private const int MAX_REDIRECTS = 5;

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
     * @param  HostResolver  $resolver  Looks up where a download would connect.
     * @param  ?string  $temporaryDirectory  Where a download is kept until it is saved; the system's temporary directory when null.
     * @param  int  $lockWait  How long, in seconds, an import waits for another import of the same id.
     */
    public function __construct(
        private ImportSource $source,
        private Configuration $configuration,
        private Http $http,
        private MetadataMapper $mapper,
        private AltAndCredit $altAndCredit,
        private HostResolver $resolver,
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
     * Replace an imported asset's file with the one Bynder serves now
     * (UAMS-Web/aether-bynder#53), keeping the asset's path, id and data.
     *
     * The file downloads through the same checks as an import, to a temporary
     * file, and is refused when Statamic would refuse it from an upload or
     * when its type differs from the asset's. Only then is it written over
     * the asset's file, through Statamic's `Asset::reupload`, so the asset's
     * metadata is refreshed and `AssetReuploaded` fires. `reupload` ignores
     * a failed write, so the file left on the disk is compared by size with
     * the download, and a mismatch fails the replacement. The new file's
     * fingerprint is set on the asset; the caller saves it.
     *
     * @param  Asset  $asset  The imported asset.
     * @param  string  $bynderId  The Bynder asset's id.
     *
     * @throws ImportFailed When the file cannot be downloaded or written; the old file is left as it was.
     * @throws BynderRequestFailed When Bynder cannot describe the asset; the old file is left as it was.
     * @throws MissingConfiguration When the connection is not configured.
     */
    public function replaceFile(Asset $asset, string $bynderId): void
    {
        // Refuse a file Statamic could not write under the asset's path, comparing as `reupload` does, before downloading it
        $source = $this->source->describe($bynderId);
        /** @var string $current Statamic declares no return type for `extension`, which returns the path's extension. */
        $current = $asset->extension();
        if ($source->extension !== $current) {
            throw ImportFailed::extensionChanged($bynderId, $current, $source->extension);
        }

        $download = $this->download($bynderId, $source);
        try {
            // Refuse a type Statamic would refuse from a Control Panel upload, as an import does
            // @pest-mutate-ignore: TrueToFalse
            $file = new UploadedFile($download, 'bynder.'.$source->extension, new MimeTypes()->guessMimeType($download), null, true);
            if (Validator::make(['file' => $file], ['file' => [new AllowedFile]])->fails()) {
                throw ImportFailed::notAllowed($bynderId, $source->extension);
            }

            $this->writeOver($asset, $bynderId, $download, $source->extension);
        } finally {
            if (is_file($download)) {
                unlink($download);
            }
        }

        // Record what the new file is told apart by, or forget the old file's fingerprint when there is nothing to record
        if ($source->fingerprint === null) {
            $asset->remove(self::FILE_KEY);
        } else {
            $asset->set(self::FILE_KEY, $source->fingerprint);
        }
    }

    /**
     * Write a downloaded file over an asset's file through `Asset::reupload`,
     * staging it on the uploads disk, where `reupload` reads a replacement
     * from, and removing the staged copy whatever happens.
     *
     * A disk reports a failed write as false unless it is set to throw, and
     * `reupload` ignores that answer, so the file left under the asset's
     * path is compared by size with the download.
     *
     * @param  Asset  $asset  The asset.
     * @param  string  $bynderId  The Bynder asset's id, named in a failure.
     * @param  string  $download  The downloaded file's path.
     * @param  string  $extension  The file's extension.
     *
     * @throws ImportFailed When the file cannot be staged or written, or a disk fails.
     */
    private function writeOver(Asset $asset, string $bynderId, string $download, string $extension): void
    {
        $uploads = null;
        $staged = 'aether-bynder/'.Str::uuid()->toString().'.'.$extension;
        try {
            // Stage the file, failing on a write the disk reports as false
            $uploads = Storage::disk(self::uploadsDisk());
            $stream = fopen($download, 'rb');
            if ($stream === false) {
                throw ImportFailed::notWritten($bynderId);
            }

            try {
                $staging = $uploads->writeStream($staged, $stream);
            } finally {
                fclose($stream);
            }

            if ($staging === false) {
                throw ImportFailed::notWritten($bynderId);
            }

            // Write it over the asset's file, and check that the file there now is the download
            $asset->reupload(new ReplacementFile($staged));
            if (self::assetDisk($asset)->size($asset->path()) !== filesize($download)) {
                throw ImportFailed::notWritten($bynderId);
            }
        } catch (FilesystemException) {
            // A disk that cannot be built, is set to throw, or cannot report the size fails the same way
            throw ImportFailed::notWritten($bynderId);
        } finally {
            $uploads?->delete($staged);
        }
    }

    /**
     * The disk Statamic reads a replacement file from.
     *
     * @return string The disk's name.
     */
    private static function uploadsDisk(): string
    {
        $disk = config('statamic.system.file_uploads_disk', 'local');

        return is_string($disk) ? $disk : 'local';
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
            if ($source->fingerprint !== null) {
                $asset->set(self::FILE_KEY, $source->fingerprint);
            }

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
        $url = $source->url;
        try {
            // Follow redirects one at a time, in at most five rounds, so each one's host is checked before it is reached
            $response = array_reduce(
                range(1, self::MAX_REDIRECTS),
                function (Response $answer) use ($bynderId, &$url, $path): Response {
                    // Once an answer is not a redirect, or names nowhere, it is the answer, and the rounds left keep it
                    $location = $answer->header('Location');
                    if (! $answer->redirect() || $location === '') {
                        return $answer;
                    }

                    $url = self::follow($url, $location);

                    return $this->fetch($bynderId, $url, $path);
                },
                $this->fetch($bynderId, $url, $path),
            );
        } catch (ConnectionException $connectionException) {
            // Log the cause without the signed URL; no answer is kept, so the failure reports no connection
            Log::warning('The file of a Bynder asset could not be downloaded.', [
                'bynder_id' => $bynderId,
                'host' => parse_url($url, PHP_URL_HOST),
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
     * Request one URL of a download, without following a redirect, after
     * checking its host and pinning the request to the address checked.
     *
     * @param  string  $bynderId  The Bynder asset's id, named in a refusal.
     * @param  string  $url  The URL.
     * @param  string  $path  The file the answer is written to.
     * @return Response The answer.
     *
     * @throws ImportFailed When the URL is refused.
     * @throws ConnectionException When the host cannot be reached.
     */
    private function fetch(string $bynderId, string $url, string $path): Response
    {
        return $this->http->timeout(self::DOWNLOAD_TIMEOUT)
            ->withoutRedirecting()
            ->withOptions(['curl' => $this->pin($bynderId, $url)])
            ->sink($path)
            ->get($url);
    }

    /**
     * The cURL options that pin a download to a public address its host
     * resolves to, after checking every address the host resolves to.
     *
     * An IP address in the URL is checked as it is and needs no pin.
     *
     * @param  string  $bynderId  The Bynder asset's id, named in a refusal.
     * @param  string  $url  The URL about to be requested.
     * @return array<int, list<string>> The options: `CURLOPT_RESOLVE` for a host name, none for an IP address.
     *
     * @throws ImportFailed When the URL is not HTTP or HTTPS with a plain host, or the host is not a public address or does not resolve.
     */
    private function pin(string $bynderId, string $url): array
    {
        // Only HTTP and HTTPS URLs with an ASCII host are fetched, since cURL would look up a non-ASCII host under another name than the one checked
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || preg_match('/[^\x21-\x7e]/', $host) === 1) {
            throw ImportFailed::refusedLocation($bynderId);
        }

        // Check an IP address as it is
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublic($literal)) {
                throw ImportFailed::refusedHost($bynderId, $host);
            }

            return [];
        }

        // Resolve a name, and refuse it when any address it resolves to is not public
        $addresses = $this->resolver->addresses($host);
        if ($addresses === []) {
            throw ImportFailed::unresolvedHost($bynderId, $host);
        }

        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                throw ImportFailed::refusedHost($bynderId, $host);
            }
        }

        // Connect to the first address checked
        $port = parse_url($url, PHP_URL_PORT);
        $port = is_int($port) ? $port : ($scheme === 'https' ? 443 : 80);

        return [CURLOPT_RESOLVE => ["{$host}:{$port}:{$addresses[0]}"]];
    }

    /**
     * Whether an IP address is a public one: not loopback, private,
     * link-local, shared, documentation or otherwise reserved, and not an
     * IPv6 address a NAT64 gateway would translate to an IPv4 one
     * (`64:ff9b::/96`, `64:ff9b:1::/48`), which PHP counts as global.
     *
     * @param  string  $address  The IP address.
     * @return bool True for a public address.
     */
    private static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        // Refuse the NAT64 prefixes, which can reach any IPv4 address behind the gateway
        // `inet_pton` returns false only for an invalid address, and `filter_var` has just validated this one
        // @pest-mutate-ignore: RemoveStringCast
        $packed = (string) inet_pton($address);

        return ! str_starts_with($packed, "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00")
            && ! str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01");
    }

    /**
     * The URL a redirect leads to, its `Location` resolved against the URL that answered with it.
     *
     * @param  string  $from  The URL that answered with the redirect.
     * @param  string  $location  The `Location` header.
     * @return string The absolute URL to request next.
     */
    private static function follow(string $from, string $location): string
    {
        // An absolute location stands as it is
        if (parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        // A scheme-relative location takes the scheme of the URL it came from
        // The URL it came from was requested, so `pin` has already found its scheme to be HTTP or HTTPS
        // @pest-mutate-ignore: RemoveStringCast
        $scheme = (string) parse_url($from, PHP_URL_SCHEME);
        if (str_starts_with($location, '//')) {
            return "{$scheme}:{$location}";
        }

        // A fragment alone leaves the URL as it was, and a query alone replaces its query
        $base = Str::before($from, '#');
        if (str_starts_with($location, '#')) {
            return $base;
        }

        if (str_starts_with($location, '?')) {
            return Str::before($base, '?').$location;
        }

        // Anything else resolves against the origin, and a relative path against the directory of the path
        $port = parse_url($from, PHP_URL_PORT);
        $origin = $scheme.'://'.parse_url($from, PHP_URL_HOST).(is_int($port) ? ":{$port}" : '');
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $path = (string) parse_url($from, PHP_URL_PATH);

        return $origin.substr($path, 0, (int) strrpos($path, '/')).'/'.$location;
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

    /**
     * The disk an asset's file is on.
     *
     * @param  Asset  $asset  The asset.
     * @return FlysystemAdapter The disk.
     */
    private static function assetDisk(Asset $asset): FlysystemAdapter
    {
        /** @var FlysystemAdapter $disk Statamic's `Asset::disk` declares no return type; it is the container's disk. */
        $disk = $asset->disk();

        return $disk;
    }
}
