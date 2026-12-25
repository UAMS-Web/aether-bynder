<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Import\HostResolver;
use UAMSWeb\Aether\Bynder\Tests\Fixtures\FixedHostResolver;

/**
 * Set up an importer test: refuse stray requests, fake waits, resolve every
 * download host to a public address, and give the test its own container
 * store, disk and temporary directory, saving into a fake portal's assets.
 * Shared by `AssetImporterTest.php` and `AssetImporterDownloadTest.php`.
 */
function bimSetUp(): void
{
    // Refuse any request a test does not fake, record waits and let them move the clock, so a lock wait always ends, and hold the Stache and locks in a fresh array cache
    Http::preventStrayRequests();
    Sleep::fake(syncWithCarbon: true);
    config()->set('cache.default', 'array');
    Cache::flush();

    // Resolve every download host to a public address, without a DNS lookup
    app()->instance(HostResolver::class, new FixedHostResolver);

    // Give this test its own container store, disk and temporary directory
    $root = sys_get_temp_dir().'/aether-bynder-import-'.uniqid('', true);
    File::ensureDirectoryExists($root.'/containers');
    File::ensureDirectoryExists($root.'/disk');
    File::ensureDirectoryExists($root.'/tmp');
    test()->importRoot = $root;
    $store = Stache::store('asset-containers');
    if ($store instanceof Store) {
        $store->directory($root.'/containers');
    }

    config()->set('filesystems.disks.bynder-test', ['driver' => 'local', 'root' => $root.'/disk', 'url' => '/bynder-test']);
    $container = AssetContainers::make('bynder');
    if ($container instanceof AssetContainer) {
        $container->disk('bynder-test');
        $container->save();
    }

    // Connect with a permanent token to a fake portal, saving into the container's `bynder` folder
    config()->set('aether-bynder', [
        'domain' => 'portal.example.test',
        'client_id' => null,
        'client_secret' => null,
        'permanent_token' => 'permanent-token-value',
        'container' => 'bynder',
        'folder' => 'bynder',
        'derivative' => null,
        'retries' => 0,
        'backoff_ms' => 100,
    ]);
    config()->set('statamic.assets.additional_uploadable_extensions', ['heic2']);
}

/**
 * Remove an importer test's directories.
 */
function bimTearDown(): void
{
    File::deleteDirectory(bimRoot());
}

/**
 * This test's own directory.
 *
 * @return string The path.
 */
function bimRoot(): string
{
    $root = test()->importRoot ?? null;

    return is_string($root) ? $root : '';
}

/**
 * The importer, keeping downloads in this test's temporary directory.
 *
 * @param  int  $lockWait  How long an import waits for another of the same id.
 * @return AssetImporter The importer.
 */
function bimImporter(int $lockWait = 30): AssetImporter
{
    return app()->makeWith(AssetImporter::class, ['temporaryDirectory' => bimRoot().'/tmp', 'lockWait' => $lockWait]);
}

/**
 * The test container.
 *
 * @return AssetContainer The container.
 */
function bimContainer(): AssetContainer
{
    $container = AssetContainers::find('bynder');
    if (! $container instanceof AssetContainer) {
        throw new RuntimeException('The test container is missing.');
    }

    return $container;
}

/**
 * The files on the test disk, relative to it, sorted, leaving out Statamic's metadata.
 *
 * @return list<string> The paths.
 */
function bimFiles(): array
{
    $files = [];
    foreach (File::allFiles(bimRoot().'/disk', true) as $file) {
        $path = str_replace('\\', '/', $file->getRelativePathname());
        if (! str_contains($path, '.meta/')) {
            $files[] = $path;
        }
    }

    sort($files);

    return $files;
}

/**
 * The files left in the temporary directory.
 *
 * @return list<string> The file names.
 */
function bimTemporaryFiles(): array
{
    return array_values(array_map(static fn (SplFileInfo $file): string => $file->getFilename(), File::files(bimRoot().'/tmp')));
}

/**
 * The bytes served as the file: a PDF, which Statamic stores without reading
 * image dimensions, so no image driver is needed.
 *
 * @return string The file's bytes.
 */
function bimImage(): string
{
    return "%PDF-1.4\n%bynder test file\n";
}

/**
 * Fake Bynder: the asset, its download location and the file.
 *
 * @param  array<string, mixed>  $media  Fields to change in the asset.
 * @param  string  $download  The download location Bynder gives.
 * @param  mixed  $file  The file's answer: a fake response, a closure given the request and its options, or null for the image.
 */
function bimFakeBynder(array $media = [], string $download = 'https://files.example.test/originals/Campus%20aerial.PDF?signature=abc', mixed $file = null): void
{
    // Read the asset fixture, changed as asked
    $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/media.json'), true, flags: JSON_THROW_ON_ERROR);
    $asset = array_replace(is_array($decoded) ? $decoded : [], $media);

    // Answer each URL by its path
    Http::fake(static function (Request $request, array $options) use ($asset, $download, $file) {
        $url = $request->url();
        if (str_contains($url, '/download/')) {
            return Http::response(['s3_file' => $download]);
        }

        if (str_contains($url, '/api/v4/media/')) {
            return Http::response($asset);
        }

        if ($file instanceof Closure) {
            return $file($request, $options);
        }

        return $file ?? Http::response(bimImage());
    });
}

/**
 * The hosts a request was pinned to, read from its cURL options.
 *
 * @param  array<mixed>  $options  The request's options.
 * @return mixed The `CURLOPT_RESOLVE` entries, or null when there are none.
 */
function bimPin(array $options): mixed
{
    $curl = $options['curl'] ?? null;

    return is_array($curl) ? ($curl[CURLOPT_RESOLVE] ?? null) : null;
}

/**
 * The requests sent so far whose URL contains a fragment.
 *
 * @param  string  $fragment  Part of the URL.
 * @return list<Request> The requests, in order.
 */
function bimRequests(string $fragment): array
{
    return array_values(Http::recorded(static fn (Request $request): bool => str_contains($request->url(), $fragment))
        ->map(static fn (array $pair): Request => $pair[0])
        ->all());
}

/**
 * Run an import and return what it throws, or null.
 *
 * @param  string  $bynderId  The Bynder id.
 * @param  ?AssetImporter  $importer  The importer, or this test's default.
 * @return ?Throwable What it threw.
 */
function bimThrown(string $bynderId = 'A1B2C3D4-0000-4000-8000-000000000001', ?AssetImporter $importer = null): ?Throwable
{
    try {
        ($importer ?? bimImporter())->import($bynderId);
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}
