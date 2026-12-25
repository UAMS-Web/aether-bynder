<?php

declare(strict_types=1);

use Facades\Statamic\Imaging\ImageValidator;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Events\AssetCreating;
use Statamic\Events\AssetSaving;
use Statamic\Events\AssetUploaded;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Stache;
use Statamic\Imaging\ImageValidator as StatamicImageValidator;
use Statamic\Stache\Stores\Store;
use Symfony\Component\Yaml\Yaml;
use UAMSWeb\Aether\Bynder\Api\Exceptions\NotFound;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Import\HostResolver;
use UAMSWeb\Aether\Bynder\Import\ImportFailed;
use UAMSWeb\Aether\Bynder\Import\ImportSource;
use UAMSWeb\Aether\Bynder\Import\SourceFile;
use UAMSWeb\Aether\Bynder\Mapping\MetadataMapper;
use UAMSWeb\Aether\Bynder\Tests\Fixtures\FixedHostResolver;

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

it('imports the original file through the asset API, recording the Bynder id', function (): void {
    // Fake Bynder, and record the upload event
    bimFakeBynder();
    Event::fake([AssetUploaded::class]);

    // Import
    $result = bimImporter()->import('  A1B2C3D4-0000-4000-8000-000000000001 ');

    // Expect one asset, created in the folder under a safe name, holding the file and the id
    $asset = $result->asset;
    expect($result->created)->toBeTrue()
        ->and($asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and($asset->container()->handle())->toBe('bynder')
        ->and($asset->get(AssetImporter::ID_KEY))->toBe('A1B2C3D4-0000-4000-8000-000000000001')
        ->and(bimFiles())->toBe(['bynder/campus-aerial.pdf'])
        ->and(File::get(bimRoot().'/disk/bynder/campus-aerial.pdf'))->toBe(bimImage())
        ->and(bimTemporaryFiles())->toBe([])
        ->and(bimRequests('files.example.test')[0]->url())->toBe('https://files.example.test/originals/Campus%20aerial.PDF?signature=abc');
    Event::assertDispatched(AssetUploaded::class, fn (AssetUploaded $event): bool => $event->asset instanceof Asset && $event->asset->path() === 'bynder/campus-aerial.pdf');
});

it('finds the imported asset again by its Bynder id, with its metadata written', function (): void {
    // Import
    bimFakeBynder();
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the container to find it by the id, from the metadata on disk
    $found = AssetImporter::existing(bimContainer(), 'A1B2C3D4-0000-4000-8000-000000000001');
    expect($found)->toBeInstanceOf(Asset::class)
        ->and($found?->path())->toBe('bynder/campus-aerial.pdf')
        ->and(File::exists(bimRoot().'/disk/bynder/.meta/campus-aerial.pdf.yaml'))->toBeTrue()
        ->and(AssetImporter::existing(bimContainer(), 'another-id'))->toBeNull();
});

it("fills the blueprint fields the container's mapping names, in the saved metadata", function (): void {
    // Give the container a blueprint, map the default fields and one metaproperty, and a field the blueprint lacks
    Blueprint::setDirectories(['default' => bimRoot().'/blueprints']);
    $blueprint = Blueprint::make('bynder');
    $blueprint->setNamespace('assets');
    $blueprint->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'caption', 'field' => ['type' => 'textarea']],
        ['handle' => 'creator', 'field' => ['type' => 'text']],
        ['handle' => 'keywords', 'field' => ['type' => 'taggable']],
    ]]);
    $blueprint->save();

    config()->set('aether-bynder.mapping', ['title' => 'name', 'caption' => 'description']);
    config()->set('aether-bynder.container_mappings', ['bynder' => [
        'creator' => 'property:photographer',
        'keywords' => 'tags',
        'department' => 'property:department',
    ]]);

    // Import
    bimFakeBynder();
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the mapped fields, and the record of them, in the metadata written to disk
    $meta = Yaml::parse(File::get(bimRoot().'/disk/bynder/.meta/campus-aerial.pdf.yaml'));
    $expected = [
        'title' => 'Campus aerial',
        'caption' => 'The campus from the north.',
        'creator' => 'Jane Example',
        'keywords' => ['campus', 'aerial'],
    ];
    expect(is_array($meta) ? $meta['data'] ?? null : null)->toBe([
        AssetImporter::ID_KEY => 'A1B2C3D4-0000-4000-8000-000000000001',
        ...$expected,
        MetadataMapper::MAPPED_KEY => $expected,
    ]);
});

it('returns the asset already imported rather than importing it again', function (): void {
    // Import twice
    bimFakeBynder();
    $first = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');
    $second = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the same asset, one file, and one download
    expect($second->created)->toBeFalse()
        ->and($second->asset->id())->toBe($first->asset->id())
        ->and(bimFiles())->toBe(['bynder/campus-aerial.pdf'])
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
    'the name' => ['bynder/campus-aerial-2.pdf', 'bynder/campus-aerial.pdf'],
    'the name and the second' => ['bynder/campus-aerial-3.pdf', 'bynder/campus-aerial.pdf', 'bynder/campus-aerial-2.pdf'],
]);

it('takes the last numbered name', function (): void {
    // Take the name and every numbered name but the last
    File::ensureDirectoryExists(bimRoot().'/disk/bynder');
    File::put(bimRoot().'/disk/bynder/campus-aerial.pdf', 'other');
    for ($number = 2; $number <= 99; $number++) {
        File::put(bimRoot()."/disk/bynder/campus-aerial-{$number}.pdf", 'other');
    }

    // Import
    bimFakeBynder();

    // Expect the hundredth name
    expect(bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001')->asset->path())->toBe('bynder/campus-aerial-100.pdf');
});

it('fails when every numbered name is taken', function (): void {
    // Take the name and every numbered name
    File::ensureDirectoryExists(bimRoot().'/disk/bynder');
    File::put(bimRoot().'/disk/bynder/campus-aerial.pdf', 'other');
    for ($number = 2; $number <= 100; $number++) {
        File::put(bimRoot()."/disk/bynder/campus-aerial-{$number}.pdf", 'other');
    }

    // Import
    bimFakeBynder();
    $thrown = bimThrown();

    // Expect the error, no new file, and the download removed
    expect($thrown?->getMessage())->toBe('No free filename was found for the Bynder asset A1B2C3D4-0000-4000-8000-000000000001. Nothing was saved.')
        ->and(bimFiles())->toHaveCount(100)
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
    'spaces, case and punctuation' => ['Campus Aerial (final)!', 'A1', 'bynder', 'bynder/campus-aerial-final.pdf'],
    'an extension in the name' => ['campus.png', 'A1', 'bynder', 'bynder/campus.pdf'],
    'accents' => ['Café Zürich', 'A1', 'bynder', 'bynder/cafe-zurich.pdf'],
    'a name with nothing usable, by its id' => ['***', 'A1B2', 'bynder', 'bynder/a1b2.pdf'],
    'neither name nor id usable' => ['***', '***', 'bynder', 'bynder/bynder-asset.pdf'],
    'no folder' => ['Campus aerial', 'A1', null, 'campus-aerial.pdf'],
    'a folder of dots' => ['Campus aerial', 'A1', '../..', 'campus-aerial.pdf'],
    'dot segments in a folder' => ['Campus aerial', 'A1', 'a/../b/./c', 'a/b/c/campus-aerial.pdf'],
    'a nested folder with unsafe characters' => ['Campus aerial', 'A1', 'from bynder/2026#1', 'from-bynder/2026-1/campus-aerial.pdf'],
]);

it('imports the derivative BYNDER_DERIVATIVE names', function (): void {
    // Ask for the web image
    config()->set('aether-bynder.derivative', 'webimage');
    bimFakeBynder(['thumbnails' => ['webimage' => 'https://portal.example.test/m/1/web-campus.pdf']]);

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the derivative downloaded, without asking for the original
    expect($result->asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and(bimRequests('/m/1/web-campus.pdf'))->toHaveCount(1)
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
    'only in the query' => ['https://files.example.test/originals/campus?name=a.pdf'],
    'too long' => ['https://files.example.test/originals/campus.abcdefghijk'],
    'punctuation' => ['https://files.example.test/originals/campus.j-g'],
]);

it('keeps an allowed extension, in lowercase', function (string $download, string $expected): void {
    // Give the download location
    bimFakeBynder(download: $download);

    // Expect the path with the extension
    expect(bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001')->asset->path())->toBe($expected);
})->with([
    'uppercase' => ['https://files.example.test/o/campus.PDF', 'bynder/campus-aerial.pdf'],
    'an encoded path' => ['https://files.example.test/o/campus%2Efinal%2ETXT', 'bynder/campus-aerial.txt'],
    'one Statamic is configured to allow' => ['https://files.example.test/o/campus.heic2', 'bynder/campus-aerial.heic2'],
]);

it('refuses a type Statamic does not allow to be uploaded, and saves nothing', function (string $extension): void {
    // Serve the file under the extension
    bimFakeBynder(download: 'https://files.example.test/o/campus.'.$extension.'?signature=abc');

    // Expect the error naming the type, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe("The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is a .{$extension} file, which Statamic does not allow to be uploaded. Nothing was saved.")
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
})->with(['html' => ['html'], 'php' => ['php'], 'php template' => ['phtml'], 'unknown' => ['z']]);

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

it('refuses an id of dots, before any request', function (string $id): void {
    // Import an id no Bynder asset has
    Http::fake();

    // Expect the error, and nothing sent
    expect(bimThrown($id)?->getMessage())->toBe("The Bynder asset id {$id} is not valid.");
    Http::assertNothingSent();
})->with(['one' => ['.'], 'two' => ['..']]);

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

    // Expect the next import not to find the lock held, and the container's lock free after it
    expect(bimImporter(0)->import('A1B2C3D4-0000-4000-8000-000000000001')->created)->toBeTrue()
        ->and(Cache::lock('aether-bynder.import-container.'.hash('sha256', 'bynder'), 1)->get())->toBeTrue();
});

it('takes the source description through the interface', function (): void {
    // Describe every asset with a stand-in source
    app()->instance(ImportSource::class, new class implements ImportSource
    {
        public function describe(string $bynderId): SourceFile
        {
            return new SourceFile('https://elsewhere.example.test/'.$bynderId.'.pdf', 'Stand-in '.$bynderId, 'pdf');
        }
    });
    Http::fake(['elsewhere.example.test/*' => Http::response(bimImage())]);

    // Import
    $result = bimImporter()->import('X9');

    // Expect the stand-in's file and name
    expect($result->asset->path())->toBe('bynder/stand-in-x9.pdf')
        ->and(File::get(bimRoot().'/disk/bynder/stand-in-x9.pdf'))->toBe(bimImage());
});

it('saves nothing, and removes the written file, when a listener stops the save', function (): void {
    // Let the upload write the file, then stop the save
    bimFakeBynder();
    Event::listen(AssetSaving::class, static fn (): bool => false);

    // Expect the error, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe("Saving the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 was stopped by a listener on Statamic's asset events. Nothing was saved.")
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
});

it('allows the download five minutes', function (): void {
    // Record the options the file's request is sent with
    $timeouts = [];
    $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/media.json'), true, flags: JSON_THROW_ON_ERROR);
    Http::fake(static function (Request $request, array $options) use (&$timeouts, $decoded) {
        if (str_contains($request->url(), '/download/')) {
            return Http::response(['s3_file' => 'https://files.example.test/o/campus.pdf']);
        }

        if (str_contains($request->url(), '/api/v4/media/')) {
            return Http::response(is_array($decoded) ? $decoded : []);
        }

        $timeouts[] = $options['timeout'] ?? null;

        return Http::response(bimImage());
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the file's request alone to allow five minutes
    expect($timeouts)->toBe([300]);
});

it('logs why the file could not be reached, without its URL', function (): void {
    // Record every log line, and fail the connection to the file
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = [$event->level, $event->message, $event->context];
    });
    bimFakeBynder(file: static fn (): never => throw new ConnectionException('cURL error 28: Operation timed out for https://files.example.test/originals/Campus%20aerial.PDF?signature=abc'));

    // Import
    bimThrown();

    // Expect the cause, with the host and without the signed URL
    expect($lines)->toBe([[
        'warning',
        'The file of a Bynder asset could not be downloaded.',
        ['bynder_id' => 'A1B2C3D4-0000-4000-8000-000000000001', 'host' => 'files.example.test', 'error' => 'cURL error 28: Operation timed out for [url]'],
    ]]);
});

it('waits for another import into the container, and gives up when it does not finish', function (): void {
    // Hold the container's lock as an import of another id would
    bimFakeBynder();
    $lock = Cache::lock('aether-bynder.import-container.'.hash('sha256', 'bynder'), 600);
    $lock->get();

    // Import without waiting
    $thrown = bimThrown(importer: bimImporter(0));
    $lock->release();

    // Expect the error, nothing saved, the download removed, and the next import unaffected
    expect($thrown?->getMessage())->toBe('Another import of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is still running. Try again shortly.')
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([])
        ->and(bimImporter(0)->import('A1B2C3D4-0000-4000-8000-000000000001')->created)->toBeTrue();
});

it("hands Statamic the file's real type, so the container's source preset applies", function (): void {
    // Give the container a source preset, and stop the upload where Statamic checks whether to apply it
    config()->set('statamic.assets.image_manipulation.presets', ['small' => ['w' => 2, 'h' => 2]]);
    $container = bimContainer();
    $container->sourcePreset('small');
    $container->save();
    // Swap in a mock without resolving the real validator, which builds an image driver the Windows runner lacks
    $validator = Mockery::mock(StatamicImageValidator::class);
    $validator->shouldReceive('isValidImage')->once()->with('jpg', 'image/jpeg')->andThrow(new RuntimeException('checked'));
    ImageValidator::swap($validator);

    // Serve the start of a JPEG under a .jpg URL
    bimFakeBynder(download: 'https://files.example.test/o/campus.jpg', file: Http::response("\xFF\xD8\xFF\xE0\x00\x10\x4A\x46\x49\x46\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"));

    // Expect the check to have been asked about a JPEG, not a file of unknown type, and nothing left behind
    expect(bimThrown()?->getMessage())->toBe('checked')
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
});

it('waits thirty seconds for another import of the same id by default', function (): void {
    // Hold the id's lock as another import would
    test()->freezeTime();
    bimFakeBynder();
    Cache::lock('aether-bynder.import.'.hash('sha256', "bynder\nA1B2C3D4-0000-4000-8000-000000000001"), 600)->get();

    // Import with the default wait
    $thrown = bimThrown(importer: app()->makeWith(AssetImporter::class, ['temporaryDirectory' => bimRoot().'/tmp']));

    // Expect it to give up after polling every quarter second for thirty seconds
    expect($thrown?->getMessage())->toBe('Another import of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is still running. Try again shortly.');
    Sleep::assertSleptTimes(119);
});

it('holds its lock ten minutes at most, a minute longer than the queued import may run', function (): void {
    // From inside an import, read whether the id's lock is still held just before and at ten minutes
    test()->freezeTime();
    $source = new class implements ImportSource
    {
        /** @var list<bool> */
        public array $free = [];

        public function describe(string $bynderId): SourceFile
        {
            $lock = Cache::lock('aether-bynder.import.'.hash('sha256', "bynder\n".$bynderId), 1);
            test()->travel(599)->seconds();
            $this->free[] = $lock->get() === true;
            test()->travel(1)->seconds();
            $this->free[] = $lock->get() === true;

            throw ImportFailed::noExtension($bynderId);
        }
    };
    app()->instance(ImportSource::class, $source);

    // Import
    bimThrown();

    // Expect the lock held at 599 seconds and expired at 600
    expect($source->free)->toBe([false, true]);
});

it('downloads into the temporary directory it is given', function (): void {
    // Count the temporary files when the asset starts to be created
    $during = null;
    bimFakeBynder();
    Event::listen(AssetCreating::class, function () use (&$during): void {
        // The event fires again from the save, after the upload has moved the file; keep the first reading
        $during ??= bimTemporaryFiles();
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect one download there then, and none now
    expect($during)->toHaveCount(1)
        ->and(bimTemporaryFiles())->toBe([]);
});

it('downloads from a host that resolves only to public addresses, connecting to the address it checked', function (): void {
    // Resolve the file's host to two public addresses, and record the cURL options its request is sent with
    $resolver = new FixedHostResolver(['files.example.test' => ['151.101.1.1', '151.101.65.1']]);
    app()->instance(HostResolver::class, $resolver);
    $pins = [];
    bimFakeBynder(download: 'https://files.example.test/o/campus.pdf', file: static function (Request $request, array $options) use (&$pins) {
        $pins[] = bimPin($options);

        return Http::response(bimImage());
    });

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the file saved, its host looked up once, and the request pinned to the first address on the URL's port
    expect($result->asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and($resolver->asked)->toBe(['files.example.test'])
        ->and($pins)->toBe([['files.example.test:443:151.101.1.1']]);
});

it('pins a plain HTTP download, and one on its own port, to that port', function (string $download, string $pin): void {
    // Record the cURL options the file's request is sent with
    $pins = [];
    bimFakeBynder(download: $download, file: static function (Request $request, array $options) use (&$pins) {
        $pins[] = bimPin($options);

        return Http::response(bimImage());
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the pin on the port the URL reaches
    expect($pins)->toBe([[$pin]]);
})->with([
    'plain HTTP' => ['http://files.example.test/o/campus.pdf', 'files.example.test:80:151.101.1.1'],
    'its own port' => ['https://files.example.test:8443/o/campus.pdf', 'files.example.test:8443:151.101.1.1'],
]);

it('refuses a host that resolves to an address that is not public, and downloads and saves nothing', function (string ...$addresses): void {
    // Resolve the file's host to the addresses
    app()->instance(HostResolver::class, new FixedHostResolver(['files.example.test' => $addresses]));
    bimFakeBynder();

    // Expect the refusal naming the host, no request for the file, and nothing left anywhere
    $thrown = bimThrown();
    expect($thrown)->toBeInstanceOf(ImportFailed::class)
        ->and($thrown?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from files.example.test, which is not a public address, so it was not downloaded. Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(0)
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
})->with([
    'loopback' => ['127.0.0.1'],
    'private' => ['10.1.2.3'],
    'link-local, the cloud metadata address' => ['169.254.169.254'],
    'shared address space' => ['100.64.0.1'],
    'unspecified' => ['0.0.0.0'],
    'IPv6 loopback' => ['::1'],
    'IPv6 unique local' => ['fd00::1'],
    'a public address beside a private one' => ['151.101.1.1', '192.168.1.10'],
]);

it('refuses an IP address in the URL that is not public, without looking it up', function (string $download, string $host): void {
    // Record lookups, and give the address as the download location
    $resolver = new FixedHostResolver;
    app()->instance(HostResolver::class, $resolver);
    bimFakeBynder(download: $download);

    // Expect the refusal naming the address, no lookup, and no request for the file
    expect(bimThrown()?->getMessage())->toBe("The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from {$host}, which is not a public address, so it was not downloaded. Nothing was saved.")
        ->and($resolver->asked)->toBe([])
        ->and(bimRequests($host))->toHaveCount(0)
        ->and(bimFiles())->toBe([]);
})->with([
    'the cloud metadata address' => ['http://169.254.169.254/latest/campus.pdf', '169.254.169.254'],
    'IPv6 loopback' => ['http://[::1]/campus.pdf', '[::1]'],
]);

it('downloads from a public IP address in the URL as it is, without a lookup or a pin', function (): void {
    // Record lookups and the cURL options the file's request is sent with
    $resolver = new FixedHostResolver;
    app()->instance(HostResolver::class, $resolver);
    $pins = [];
    bimFakeBynder(download: 'https://151.101.1.1/o/campus.pdf', file: static function (Request $request, array $options) use (&$pins) {
        $pins[] = $options['curl'] ?? null;

        return Http::response(bimImage());
    });

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the file saved with no lookup and no pin
    expect($result->asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and($resolver->asked)->toBe([])
        ->and($pins)->toBe([[]]);
});

it('refuses a host that does not resolve, and saves nothing', function (): void {
    // Resolve the file's host to nothing
    app()->instance(HostResolver::class, new FixedHostResolver(['files.example.test' => []]));
    bimFakeBynder();

    // Expect the refusal naming the host, and no request for the file
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from files.example.test, which could not be resolved. Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(0)
        ->and(bimFiles())->toBe([]);
});

it('follows a redirect to a public host, checking and pinning it too', function (string $location, string $next): void {
    // Redirect the file once, and record each request's pin
    $resolver = new FixedHostResolver(['cdn.example.test' => ['151.101.65.1']]);
    app()->instance(HostResolver::class, $resolver);
    $seen = [];
    bimFakeBynder(download: 'https://files.example.test/o/campus.pdf?signature=abc', file: static function (Request $request, array $options) use (&$seen, $location) {
        $seen[] = [$request->url(), bimPin($options)];

        return count($seen) === 1 ? Http::response('', 302, ['Location' => $location]) : Http::response(bimImage());
    });

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the file saved from where the redirect led, both hops pinned
    expect($result->asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and(array_column($seen, 0))->toBe(['https://files.example.test/o/campus.pdf?signature=abc', $next])
        ->and($seen[1][1])->toBe([str_contains($next, 'cdn.') ? 'cdn.example.test:443:151.101.65.1' : 'files.example.test:443:151.101.1.1'])
        ->and(bimTemporaryFiles())->toBe([]);
})->with([
    'another host' => ['https://cdn.example.test/x/campus.pdf', 'https://cdn.example.test/x/campus.pdf'],
    'scheme-relative' => ['//cdn.example.test/x/campus.pdf', 'https://cdn.example.test/x/campus.pdf'],
    'an absolute path' => ['/x/campus.pdf', 'https://files.example.test/x/campus.pdf'],
    'a relative path' => ['next/campus.pdf', 'https://files.example.test/o/next/campus.pdf'],
    'a query alone' => ['?signature=def', 'https://files.example.test/o/campus.pdf?signature=def'],
    'a fragment alone' => ['#part', 'https://files.example.test/o/campus.pdf?signature=abc'],
    'an uppercase scheme' => ['HTTPS://cdn.example.test/x/campus.pdf', 'https://cdn.example.test/x/campus.pdf'],
]);

it('refuses a redirect to a host that is not public, and leaves nothing behind', function (string $location, string $host): void {
    // Redirect the file to an internal host
    app()->instance(HostResolver::class, new FixedHostResolver(['internal.example.test' => ['10.0.0.8']]));
    bimFakeBynder(file: static fn (): mixed => Http::response('moved', 302, ['Location' => $location]));

    // Expect the refusal naming the host, only the first hop requested, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe("The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from {$host}, which is not a public address, so it was not downloaded. Nothing was saved.")
        ->and(bimRequests('files.example.test'))->toHaveCount(1)
        ->and(bimRequests('internal.example.test'))->toHaveCount(0)
        ->and(bimRequests('169.254.169.254'))->toHaveCount(0)
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([])
        ->and(AssetImporter::existing(bimContainer(), 'A1B2C3D4-0000-4000-8000-000000000001'))->toBeNull();
})->with([
    'a name resolving to a private address' => ['https://internal.example.test/campus.pdf', 'internal.example.test'],
    'the cloud metadata address' => ['http://169.254.169.254/latest/meta-data/', '169.254.169.254'],
    'a NAT64 address' => ['http://[64:ff9b::a9fe:a9fe]/latest/meta-data/', '[64:ff9b::a9fe:a9fe]'],
    'a local-use NAT64 address' => ['http://[64:ff9b:1::a9fe:a9fe]/latest/meta-data/', '[64:ff9b:1::a9fe:a9fe]'],
]);

it('refuses a location that is not HTTP or HTTPS with a plain host, without naming it', function (string $download, bool $redirect): void {
    // Record lookups, and give the location as the download, or as a redirect from it
    $resolver = new FixedHostResolver;
    app()->instance(HostResolver::class, $resolver);
    $redirect
        ? bimFakeBynder(file: static fn (): mixed => Http::response('moved', 302, ['Location' => $download]))
        : bimFakeBynder(download: $download);

    // Expect the refusal without the location, a lookup only of the host that redirected, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from a location that is not an HTTP or HTTPS address with a plain host name, so it was not downloaded. Nothing was saved.')
        ->and($resolver->asked)->toBe($redirect ? ['files.example.test'] : [])
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
})->with([
    'a file redirect' => ['file:///etc/passwd.pdf', true],
    'an FTP redirect' => ['ftp://files.example.test/campus.pdf', true],
    'a non-ASCII host, which cURL would look up under another name' => ["https://b\u{fc}cher.example.test/campus.pdf", false],
    'a non-ASCII host in a redirect' => ["https://b\u{fc}cher.example.test/campus.pdf", true],
    'no scheme' => ['//files.example.test/o/campus.pdf', false],
    'no host in a redirect' => ['http:/campus.pdf', true],
]);

it('reports no connection when a redirect leads to a host that cannot be reached', function (): void {
    // Redirect the file to a host whose connection fails
    bimFakeBynder(file: static function (Request $request): mixed {
        if (str_contains($request->url(), 'cdn.example.test')) {
            throw new ConnectionException('cURL error 7: Failed to connect to cdn.example.test');
        }

        return Http::response('', 302, ['Location' => 'https://cdn.example.test/x/campus.pdf']);
    });

    // Expect the failure naming no connection, rather than the redirect, and nothing left
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 could not be downloaded (no connection). Nothing was saved.')
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
});

it('stops after five redirects, and saves nothing', function (): void {
    // Redirect the file to itself every time
    bimFakeBynder(file: static fn (): mixed => Http::response('', 302, ['Location' => '/o/again.pdf']));

    // Expect the first request and five redirects, then the failure naming the redirect, and nothing left
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 could not be downloaded (HTTP 302). Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(6)
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
});

it('treats a redirect with no location as the answer, and saves nothing', function (): void {
    // Answer the file with a redirect that names nowhere
    bimFakeBynder(file: Http::response('', 302));

    // Expect one request and the failure naming the redirect
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 could not be downloaded (HTTP 302). Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(1)
        ->and(bimTemporaryFiles())->toBe([]);
});

it('resolves a relative redirect against a URL on its own port', function (): void {
    // Redirect from a URL on its own port to an absolute path
    $seen = [];
    bimFakeBynder(download: 'https://files.example.test:8443/o/campus.pdf', file: static function (Request $request) use (&$seen) {
        $seen[] = $request->url();

        return count($seen) === 1 ? Http::response('', 302, ['Location' => '/x/campus.pdf']) : Http::response(bimImage());
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the redirect to keep the port
    expect($seen)->toBe(['https://files.example.test:8443/o/campus.pdf', 'https://files.example.test:8443/x/campus.pdf']);
});

it('resolves a relative redirect against a URL with no path, and a fragment redirect without the fragment it came with', function (): void {
    // Redirect to a URL with no path, which redirects to a relative name, which redirects to a fragment
    $answers = [
        Http::response('', 302, ['Location' => 'https://cdn.example.test']),
        Http::response('', 302, ['Location' => 'campus.pdf#old']),
        Http::response('', 302, ['Location' => '#part']),
        Http::response(bimImage()),
    ];
    $seen = [];
    bimFakeBynder(download: 'https://files.example.test/o/campus.pdf', file: static function (Request $request) use (&$seen, &$answers): ?PromiseInterface {
        $seen[] = $request->url();

        return array_shift($answers);
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the name resolved against the root, and the fragment dropped
    expect($seen)->toBe([
        'https://files.example.test/o/campus.pdf',
        'https://cdn.example.test',
        'https://cdn.example.test/campus.pdf#old',
        'https://cdn.example.test/campus.pdf',
    ]);
});
