<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Events\AssetCreating;
use Statamic\Events\AssetUploaded;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\Bynder\Api\Exceptions\NotFound;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Import\ImportSource;
use UAMSWeb\Aether\Bynder\Import\SourceFile;

/**
 * The importer copies a Bynder asset's file into the configured container
 * through Statamic's asset API, records the Bynder id, returns an asset
 * already imported, picks a free name, and saves nothing when the download
 * fails (UAMS-Web/aether-bynder#7). Every request is faked, and each test has
 * its own container directory, disk and temporary directory.
 *
 * @command  vendor/bin/pest tests/Integration/Import/AssetImporterTest.php
 */
beforeEach(function (): void {
    // Refuse any request a test does not fake, record waits, and hold the Stache and locks in a fresh array cache
    Http::preventStrayRequests();
    Sleep::fake();
    config()->set('cache.default', 'array');
    Cache::flush();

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
});

afterEach(function (): void {
    // Remove this test's directories
    File::deleteDirectory(bimRoot());
});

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
 * A 1x1 JPEG, so Statamic can read the image's dimensions when it writes the metadata.
 *
 * @return string The file's bytes.
 */
function bimImage(): string
{
    return (string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/pixel.jpg');
}

/**
 * Fake Bynder: the asset, its download location and the file.
 *
 * @param  array<string, mixed>  $media  Fields to change in the asset.
 * @param  string  $download  The download location Bynder gives.
 * @param  mixed  $file  The file's answer: a fake response, or null for the image.
 */
function bimFakeBynder(array $media = [], string $download = 'https://files.example.test/originals/Campus%20aerial.JPG?signature=abc', mixed $file = null): void
{
    // Read the asset fixture, changed as asked
    $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/media.json'), true, flags: JSON_THROW_ON_ERROR);
    $asset = array_replace(is_array($decoded) ? $decoded : [], $media);

    // Answer each URL by its path
    Http::fake(static function (Request $request) use ($asset, $download, $file) {
        $url = $request->url();
        if (str_contains($url, '/download/')) {
            return Http::response(['s3_file' => $download]);
        }

        if (str_contains($url, '/api/v4/media/')) {
            return Http::response($asset);
        }

        if ($file instanceof Closure) {
            return $file($request);
        }

        return $file ?? Http::response(bimImage());
    });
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

it('imports the original file through the asset API, recording the Bynder id', function (): void {
    // Fake Bynder, and record the upload event
    bimFakeBynder();
    Event::fake([AssetUploaded::class]);

    // Import
    $result = bimImporter()->import('  A1B2C3D4-0000-4000-8000-000000000001 ');

    // Expect one asset, created in the folder under a safe name, holding the file and the id
    $asset = $result->asset;
    expect($result->created)->toBeTrue()
        ->and($asset->path())->toBe('bynder/campus-aerial.jpg')
        ->and($asset->container()->handle())->toBe('bynder')
        ->and($asset->get(AssetImporter::ID_KEY))->toBe('A1B2C3D4-0000-4000-8000-000000000001')
        ->and(bimFiles())->toBe(['bynder/campus-aerial.jpg'])
        ->and(File::get(bimRoot().'/disk/bynder/campus-aerial.jpg'))->toBe(bimImage())
        ->and(bimTemporaryFiles())->toBe([])
        ->and(bimRequests('files.example.test')[0]->url())->toBe('https://files.example.test/originals/Campus%20aerial.JPG?signature=abc');
    Event::assertDispatched(AssetUploaded::class, fn (AssetUploaded $event): bool => $event->asset instanceof Asset && $event->asset->path() === 'bynder/campus-aerial.jpg');
});

it('finds the imported asset again by its Bynder id, with its metadata written', function (): void {
    // Import
    bimFakeBynder();
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the container to find it by the id, from the metadata on disk
    $found = AssetImporter::existing(bimContainer(), 'A1B2C3D4-0000-4000-8000-000000000001');
    expect($found)->toBeInstanceOf(Asset::class)
        ->and($found?->path())->toBe('bynder/campus-aerial.jpg')
        ->and(File::exists(bimRoot().'/disk/bynder/.meta/campus-aerial.jpg.yaml'))->toBeTrue()
        ->and(AssetImporter::existing(bimContainer(), 'another-id'))->toBeNull();
});

it('returns the asset already imported rather than importing it again', function (): void {
    // Import twice
    bimFakeBynder();
    $first = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');
    $second = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the same asset, one file, and one download
    expect($second->created)->toBeFalse()
        ->and($second->asset->id())->toBe($first->asset->id())
        ->and(bimFiles())->toBe(['bynder/campus-aerial.jpg'])
        ->and(bimRequests('files.example.test'))->toHaveCount(1)
        ->and(bimRequests('/api/v4/media/'))->toHaveCount(2);
});

it('numbers the name when a file already holds it', function (string $expected, string ...$taken): void {
    // Put files that are not Bynder imports at the names
    foreach ($taken as $path) {
        File::ensureDirectoryExists(dirname(bimRoot().'/disk/'.$path));
        File::put(bimRoot().'/disk/'.$path, 'other');
    }

    // Import
    bimFakeBynder();
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the next free name, and the other files untouched
    expect($result->asset->path())->toBe($expected)
        ->and(File::get(bimRoot().'/disk/'.$taken[0]))->toBe('other');
})->with([
    'the name' => ['bynder/campus-aerial-2.jpg', 'bynder/campus-aerial.jpg'],
    'the name and the second' => ['bynder/campus-aerial-3.jpg', 'bynder/campus-aerial.jpg', 'bynder/campus-aerial-2.jpg'],
]);

it('fails when every numbered name is taken', function (): void {
    // Take the name and every numbered name
    File::ensureDirectoryExists(bimRoot().'/disk/bynder');
    File::put(bimRoot().'/disk/bynder/campus-aerial.jpg', 'other');
    for ($number = 2; $number <= 1000; $number++) {
        File::put(bimRoot()."/disk/bynder/campus-aerial-{$number}.jpg", 'other');
    }

    // Import
    bimFakeBynder();
    $thrown = bimThrown();

    // Expect the error, no new file, and the download removed
    expect($thrown?->getMessage())->toBe('No free filename was found for the Bynder asset A1B2C3D4-0000-4000-8000-000000000001. Nothing was saved.')
        ->and(bimFiles())->toHaveCount(1000)
        ->and(bimTemporaryFiles())->toBe([]);
});

it('makes the name and the folder safe', function (string $name, string $id, ?string $folder, string $expected): void {
    // Name the asset, and set the folder
    config()->set('aether-bynder.folder', $folder);
    bimFakeBynder(['name' => $name, 'id' => $id]);

    // Import
    $result = bimImporter()->import($id);

    // Expect the safe path
    expect($result->asset->path())->toBe($expected);
})->with([
    'spaces, case and punctuation' => ['Campus Aerial (final)!', 'A1', 'bynder', 'bynder/campus-aerial-final.jpg'],
    'an extension in the name' => ['campus.png', 'A1', 'bynder', 'bynder/campus.jpg'],
    'accents' => ['Café Zürich', 'A1', 'bynder', 'bynder/cafe-zurich.jpg'],
    'a name with nothing usable, by its id' => ['***', 'A1B2', 'bynder', 'bynder/a1b2.jpg'],
    'neither name nor id usable' => ['***', '***', 'bynder', 'bynder/bynder-asset.jpg'],
    'no folder' => ['Campus aerial', 'A1', null, 'campus-aerial.jpg'],
    'a nested folder with unsafe characters' => ['Campus aerial', 'A1', 'from bynder/2026#1', 'from-bynder/2026-1/campus-aerial.jpg'],
]);

it('imports the derivative BYNDER_DERIVATIVE names', function (): void {
    // Ask for the web image
    config()->set('aether-bynder.derivative', 'webimage');
    bimFakeBynder();

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the derivative downloaded, without asking for the original
    expect($result->asset->path())->toBe('bynder/campus-aerial.jpg')
        ->and(bimRequests('/m/1/web-campus.jpg'))->toHaveCount(1)
        ->and(bimRequests('/download/'))->toHaveCount(0);
});

it('fails when the asset lacks the derivative, and saves nothing', function (): void {
    // Ask for a derivative the asset does not have
    config()->set('aether-bynder.derivative', 'banner');
    bimFakeBynder();

    // Expect the error naming it, and nothing saved
    expect(bimThrown()?->getMessage())->toBe('The Bynder asset A1B2C3D4-0000-4000-8000-000000000001 has no banner derivative, which BYNDER_DERIVATIVE names.')
        ->and(bimFiles())->toBe([]);
});

it('fails on a file with no usable extension, and downloads nothing', function (string $download): void {
    // Give a download location without a usable extension
    bimFakeBynder(download: $download);

    // Expect the error, and no download
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 has no extension to save it with.')
        ->and(bimRequests('files.example.test'))->toHaveCount(0)
        ->and(bimFiles())->toBe([]);
})->with([
    'none' => ['https://files.example.test/originals/campus'],
    'only in the query' => ['https://files.example.test/originals/campus?name=a.jpg'],
    'too long' => ['https://files.example.test/originals/campus.abcdefghijk'],
    'punctuation' => ['https://files.example.test/originals/campus.j-g'],
]);

it('keeps an extension of up to ten letters and digits, in lowercase', function (string $download, string $expected): void {
    // Give the download location
    bimFakeBynder(download: $download);

    // Expect the path with the extension
    expect(bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001')->asset->path())->toBe($expected);
})->with([
    'ten characters' => ['https://files.example.test/o/campus.ABCDEFGH10', 'bynder/campus-aerial.abcdefgh10'],
    'one character' => ['https://files.example.test/o/campus.z', 'bynder/campus-aerial.z'],
    'an encoded path' => ['https://files.example.test/o/campus%2Efinal%2EJPEG', 'bynder/campus-aerial.jpeg'],
]);

it('leaves no asset, no file and no download behind when the download fails', function (mixed $file, string $cause): void {
    // Fail the file's download
    bimFakeBynder(file: $file);

    // Expect the error naming the cause, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe("The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 could not be downloaded ({$cause}). Nothing was saved.")
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([])
        ->and(AssetImporter::existing(bimContainer(), 'A1B2C3D4-0000-4000-8000-000000000001'))->toBeNull();
})->with([
    'not found' => fn (): array => [Http::response('missing', 404), 'HTTP 404'],
    'forbidden' => fn (): array => [Http::response('expired', 403), 'HTTP 403'],
    'no connection' => fn (): array => [Http::failedConnection(), 'no connection'],
]);

it('saves nothing, and removes the download, when a listener stops the upload', function (): void {
    // Stop every asset from being created
    bimFakeBynder();
    Event::listen(AssetCreating::class, static fn (): bool => false);

    // Expect the error, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe("Saving the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 was stopped by a listener on Statamic's asset events. Nothing was saved.")
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
});

it('raises a Bynder error describing the asset, and saves nothing', function (): void {
    // Answer the asset's request with not found
    Http::fake(['portal.example.test/*' => Http::response([], 404)]);

    // Expect Bynder's error, and nothing saved
    expect(bimThrown())->toBeInstanceOf(NotFound::class)
        ->and(bimFiles())->toBe([]);
});

it('refuses an empty id, before any request', function (string $id): void {
    // Import an empty id
    Http::fake();

    // Expect the error, and nothing sent
    expect(bimThrown($id)?->getMessage())->toBe('A Bynder asset id is needed to import an asset.');
    Http::assertNothingSent();
})->with(['empty' => [''], 'only spaces' => ['   ']]);

it('refuses to import without a container that exists, before any request', function (?string $container, string $message): void {
    // Name no container, or one that does not exist
    config()->set('aether-bynder.container', $container);
    Http::fake();

    // Expect the error, and nothing sent
    expect(bimThrown()?->getMessage())->toBe($message);
    Http::assertNothingSent();
})->with([
    'none set' => [null, 'No asset container is set for Bynder imports. Set BYNDER_CONTAINER to the handle of one.'],
    'unknown' => ['missing', 'The asset container missing that BYNDER_CONTAINER names does not exist.'],
]);

it('waits for another import of the same id, and gives up when it does not finish', function (): void {
    // Hold the id's lock as another import would
    bimFakeBynder();
    $lock = Cache::lock('aether-bynder.import.'.hash('sha256', "bynder\nA1B2C3D4-0000-4000-8000-000000000001"), 600);
    $lock->get();

    // Import without waiting
    $thrown = bimThrown(importer: bimImporter(0));
    $lock->release();

    // Expect the error, nothing sent, and an import of another id unaffected
    expect($thrown?->getMessage())->toBe('Another import of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is still running. Try again shortly.')
        ->and(bimRequests('portal.example.test'))->toHaveCount(0)
        ->and(bimImporter(0)->import('A1B2C3D4-0000-4000-8000-000000000001')->created)->toBeTrue();
});

it('releases the lock after an import, whether it succeeded or failed', function (): void {
    // Fail the first download and answer the second
    $downloads = 0;
    bimFakeBynder(file: static function () use (&$downloads) {
        $downloads++;

        return $downloads === 1 ? Http::response('missing', 404) : Http::response(bimImage());
    });

    // Fail one import
    bimThrown(importer: bimImporter(0));

    // Expect the next import not to find the lock held
    expect(bimImporter(0)->import('A1B2C3D4-0000-4000-8000-000000000001')->created)->toBeTrue();
});

it('takes the source description through the interface', function (): void {
    // Describe every asset with a stand-in source
    app()->instance(ImportSource::class, new class implements ImportSource
    {
        public function describe(string $bynderId): SourceFile
        {
            return new SourceFile('https://elsewhere.example.test/'.$bynderId.'.jpg', 'Stand-in '.$bynderId, 'jpg');
        }
    });
    Http::fake(['elsewhere.example.test/*' => Http::response(bimImage())]);

    // Import
    $result = bimImporter()->import('X9');

    // Expect the stand-in's file and name
    expect($result->asset->path())->toBe('bynder/stand-in-x9.jpg')
        ->and(File::get(bimRoot().'/disk/bynder/stand-in-x9.jpg'))->toBe(bimImage());
});
