<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Psr\Http\Message\StreamInterface;
use Statamic\Assets\Asset;
use Statamic\Events\AssetReuploaded;
use Statamic\Facades\Asset as Assets;
use Statamic\Facades\Stache;
use UAMSWeb\Aether\Bynder\Api\Media;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Import\BynderSource;
use UAMSWeb\Aether\Bynder\Sync\AssetSynchronizer;

require_once __DIR__.'/../Import/AssetImporterHelpers.php';

/**
 * A sync brings in a file Bynder replaced, under the same path, and leaves a
 * file it cannot bring in as it was (UAMS-Web/aether-bynder#53). Every
 * request is faked, every download host resolves to a public address unless
 * the URL names one, and each test has its own container directory and disk.
 *
 * @command  vendor/bin/pest tests/Integration/Sync/FileReplacementTest.php
 */
beforeEach(function (): void {
    bimSetUp();

    // Sync through an importer that keeps its downloads in this test's directory, staging replacements on this test's own uploads disk
    app()->instance(AssetImporter::class, bimImporter());
    File::ensureDirectoryExists(bimRoot().'/uploads');
    config()->set('filesystems.disks.replacement-uploads', ['driver' => 'local', 'root' => bimRoot().'/uploads']);
    config()->set('statamic.system.file_uploads_disk', 'replacement-uploads');
    Storage::forgetDisk(['replacement-uploads', 'bynder-test']);

    // Keep Statamic's listeners off a reupload: clearing the Glide cache builds an image driver, and a runner without GD has none
    Event::fake([AssetReuploaded::class]);

    // Answer from what the test serves now: a fake answers with its first stub that answers, so one stub reads the state
    frServe([]);
    Http::fake(static function (Request $request): mixed {
        /** @var array{0: array<string, mixed>, 1: string, 2: Closure(): mixed} $served */
        $served = test()->frServed;
        [$media, $download, $file] = $served;
        $url = $request->url();
        if (str_contains($url, '/download/')) {
            return Http::response(['s3_file' => $download]);
        }

        if (str_contains($url, '/api/v4/media/')) {
            $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/media.json'), true, flags: JSON_THROW_ON_ERROR);

            return Http::response(array_replace(is_array($decoded) ? $decoded : [], $media));
        }

        return $file();
    });
});

/**
 * Serve the fixture asset changed as asked, its download location and its file.
 *
 * @param  array<string, mixed>  $media  Fields to change in the asset.
 * @param  string  $download  The download location Bynder gives.
 * @param  ?Closure(): mixed  $file  The file's answer, or null for the imported file.
 */
function frServe(array $media, string $download = 'https://files.example.test/originals/Campus%20aerial.PDF?signature=abc', ?Closure $file = null): void
{
    test()->frServed = [$media, $download, $file ?? static fn (): mixed => Http::response(bimImage())];
}

afterEach(function (): void {
    bimTearDown();
});

/**
 * The bytes of the file Bynder serves after the replacement.
 *
 * @return string The file's bytes.
 */
function frNewFile(): string
{
    return "%PDF-1.4\n%the replacement\n";
}

/**
 * Import the fixture asset, served at a size, and give it a value an editor set.
 *
 * @param  array<string, mixed>  $media  Fields to change in the asset.
 * @param  ?string  $download  The download location Bynder gives, or null for the fixture's.
 * @return Asset The imported asset.
 */
function frImported(array $media = ['fileSize' => 1000], ?string $download = null): Asset
{
    $download === null ? frServe($media) : frServe($media, $download);
    $asset = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001')->asset;
    $asset->set('note', 'Kept by the editor');
    $asset->save();

    return $asset;
}

/**
 * The imported asset as stored now, read afresh.
 *
 * @return Asset The asset.
 */
function frFresh(): Asset
{
    Stache::clear();
    $asset = Assets::find('bynder::bynder/campus-aerial.pdf');
    if (! $asset instanceof Asset) {
        throw new RuntimeException('The imported asset is missing.');
    }

    return $asset;
}

/**
 * The bytes of the imported asset's file on the disk.
 *
 * @return string The bytes.
 */
function frContents(): string
{
    return (string) file_get_contents(bimRoot().'/disk/bynder/campus-aerial.pdf');
}

/**
 * Sync the imported asset after Bynder changed it as asked, serving the file given.
 *
 * @param  array<string, mixed>  $media  Fields to change in the asset.
 * @param  string  $download  The download location Bynder gives.
 * @param  ?Closure(): mixed  $file  The file's answer, or null for the replacement.
 * @return string The sync's result.
 */
function frSync(array $media, string $download = 'https://files.example.test/originals/Campus%20aerial.PDF?signature=new', ?Closure $file = null): string
{
    frServe(['dateModified' => '2026-03-01T00:00:00Z', ...$media], $download, $file ?? static fn (): mixed => Http::response(frNewFile()));

    return app(AssetSynchronizer::class)->sync(frFresh());
}

/**
 * How many requests have been sent so far.
 *
 * @return int The count.
 */
function frSent(): int
{
    return Http::recorded()->count();
}

/**
 * How many requests sent after a point downloaded a file or asked for a download location.
 *
 * @param  int  $from  How many requests had been sent at that point.
 * @return int The count.
 */
function frDownloadsSince(int $from): int
{
    return Http::recorded()
        ->slice($from)
        ->filter(static fn (array $pair): bool => ! str_contains($pair[0]->url(), 'portal.example.test') || str_contains($pair[0]->url(), '/download/'))
        ->count();
}

it('records the size of the original it imported', function (): void {
    frImported();

    expect(frFresh()->get(AssetImporter::FILE_KEY))->toBe('size:1000');
});

it('records nothing to tell the file by when Bynder sends no size', function (): void {
    frImported([]);

    expect(frFresh()->get(AssetImporter::FILE_KEY))->toBeNull();
});

it("brings in a replaced file under the same path, keeping the asset's data", function (): void {
    frImported();
    $id = frFresh()->id();

    $result = frSync(['fileSize' => 2000]);

    $asset = frFresh();
    expect($result)->toBe('replaced')
        ->and(frContents())->toBe(frNewFile())
        ->and($asset->id())->toBe($id)
        ->and($asset->get('note'))->toBe('Kept by the editor')
        ->and($asset->get(AssetImporter::ID_KEY))->toBe('A1B2C3D4-0000-4000-8000-000000000001')
        ->and($asset->get(AssetImporter::FILE_KEY))->toBe('size:2000')
        ->and(AssetSynchronizer::record($asset)['result'])->toBe('replaced')
        ->and($asset->size())->toBe(strlen(frNewFile()))
        ->and(bimFiles())->toBe(['bynder/campus-aerial.pdf'])
        ->and(bimTemporaryFiles())->toBe([])
        ->and(File::allFiles(bimRoot().'/uploads'))->toBe([]);
    Event::assertDispatched(AssetReuploaded::class, static fn (AssetReuploaded $event): bool => $event->asset instanceof Asset && $event->asset->id() === $id);
});

it('keeps the old file and records a failure when the replacement cannot be staged', function (): void {
    frImported();
    File::put(bimRoot().'/blocked', 'a file where the uploads folder would be');
    config()->set('filesystems.disks.replacement-uploads.root', bimRoot().'/blocked');
    Storage::forgetDisk('replacement-uploads');

    $result = frSync(['fileSize' => 2000]);

    expect($result)->toBe('failed')
        ->and(frContents())->toBe(bimImage())
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('size:1000')
        ->and(bimTemporaryFiles())->toBe([]);
});

it('keeps the old file and records a failure when the uploads disk reports the staging write as failed', function (): void {
    frImported();

    // Refuse every write to the uploads disk, reporting it as false, as a disk not set to throw does
    $disk = Storage::disk('replacement-uploads');
    Storage::set('replacement-uploads', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends FilesystemAdapter
    {
        /**
         * Refuse the write.
         *
         * @param  string  $path  The path.
         * @param  StreamInterface|Illuminate\Http\File|UploadedFile|string|resource  $contents  The contents.
         * @param  mixed  $options  The options.
         * @return bool False.
         */
        #[Override]
        public function put($path, $contents, $options = []): bool
        {
            return false;
        }
    });

    $result = frSync(['fileSize' => 2000]);

    expect($result)->toBe('failed')
        ->and(frContents())->toBe(bimImage())
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('size:1000')
        ->and(bimTemporaryFiles())->toBe([]);
});

it('records a failure, to try again, when the new file is not written over the old one', function (): void {
    frImported();

    // Refuse the write over the asset's file, reporting it as false, as a disk not set to throw does
    $disk = Storage::disk('bynder-test');

    Storage::set('bynder-test', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends FilesystemAdapter
    {
        /**
         * Refuse the asset's file, and write anything else.
         *
         * @param  string  $path  The path.
         * @param  StreamInterface|Illuminate\Http\File|UploadedFile|string|resource  $contents  The contents.
         * @param  mixed  $options  The options.
         * @return string|bool False for the asset's file.
         */
        #[Override]
        public function put($path, $contents, $options = []): string|bool
        {
            return $path === 'bynder/campus-aerial.pdf' ? false : parent::put($path, $contents, $options);
        }
    });

    $result = frSync(['fileSize' => 2000]);

    expect($result)->toBe('failed')
        ->and(frContents())->toBe(bimImage())
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('size:1000')
        ->and(AssetSynchronizer::record(frFresh())['result'])->toBe('failed')
        ->and(File::allFiles(bimRoot().'/uploads'))->toBe([]);
});

it("stages the replacement under a name of its own in the add-on's folder", function (): void {
    frImported();

    // Record each path written to the uploads disk
    $disk = Storage::disk('replacement-uploads');
    $spy = new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends FilesystemAdapter
    {
        /** @var list<string> The paths written, in order. */
        public array $written = [];

        /**
         * Record the path, then write.
         *
         * @param  string  $path  The path.
         * @param  StreamInterface|Illuminate\Http\File|UploadedFile|string|resource  $contents  The contents.
         * @param  mixed  $options  The options.
         * @return string|bool What the write returned.
         */
        #[Override]
        public function put($path, $contents, $options = []): string|bool
        {
            $this->written[] = $path;

            return parent::put($path, $contents, $options);
        }
    };
    Storage::set('replacement-uploads', $spy);

    expect(frSync(['fileSize' => 2000]))->toBe('replaced')
        ->and($spy->written)->toHaveCount(1)
        ->and($spy->written[0] ?? '')->toMatch('#^aether-bynder/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.pdf$#')
        ->and(File::allFiles(bimRoot().'/uploads'))->toBe([]);
});

it('brings in no file of a type no longer allowed for uploads', function (): void {
    // Import a type allowed then, and take it off the allowed list
    config()->set('statamic.assets.additional_uploadable_extensions', ['xyz']);
    frImported(download: 'https://files.example.test/originals/campus.xyz?signature=abc');
    config()->set('statamic.assets.additional_uploadable_extensions', []);

    frServe(['dateModified' => '2026-03-01T00:00:00Z', 'fileSize' => 2000], 'https://files.example.test/originals/campus.xyz?signature=new', static fn (): mixed => Http::response(frNewFile()));
    Stache::clear();
    $imported = Assets::find('bynder::bynder/campus-aerial.xyz');
    if (! $imported instanceof Asset) {
        throw new RuntimeException('The imported asset is missing.');
    }

    $result = app(AssetSynchronizer::class)->sync($imported);

    Stache::clear();
    $asset = Assets::find('bynder::bynder/campus-aerial.xyz');
    if (! $asset instanceof Asset) {
        throw new RuntimeException('The imported asset is missing.');
    }

    expect($result)->toBe('failed')
        ->and($asset->get(AssetImporter::FILE_KEY))->toBe('size:1000')
        ->and(File::get(bimRoot().'/disk/bynder/campus-aerial.xyz'))->toBe(bimImage());
});

it('forgets the old fingerprint when the new file has none to record', function (): void {
    $asset = frImported();
    frServe([]);

    app(AssetImporter::class)->replaceFile($asset, 'A1B2C3D4-0000-4000-8000-000000000001');

    expect($asset->has(AssetImporter::FILE_KEY))->toBeFalse()
        ->and(frContents())->toBe(bimImage());
});

it('keeps the recorded fingerprint when Bynder stops sending a size', function (): void {
    frImported();

    expect(frSync(['fileSize' => null]))->toBe('updated')
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('size:1000');
});

it('takes the current fingerprint when the derivative setting changed since the import, downloading nothing', function (): void {
    frImported();
    config()->set('aether-bynder.derivative', 'webimage');
    $from = frSent();

    $result = frSync(['fileSize' => 2000]);

    expect($result)->toBe('updated')
        ->and(frDownloadsSince($from))->toBe(0)
        ->and(frContents())->toBe(bimImage())
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('url:https://portal.example.test/m/1/web-campus.jpg');
});

it('downloads nothing when the file did not change', function (): void {
    frImported();
    $from = frSent();

    $result = frSync(['fileSize' => 1000]);

    expect($result)->toBe('updated')
        ->and(frSent())->toBeGreaterThan($from)
        ->and(frDownloadsSince($from))->toBe(0)
        ->and(frContents())->toBe(bimImage());
});

it('leaves an unchanged record alone, file and all', function (): void {
    frImported();
    expect(frSync(['fileSize' => 2000]))->toBe('replaced');
    $from = frSent();

    expect(frSync(['fileSize' => 2000]))->toBe('unchanged')
        ->and(frDownloadsSince($from))->toBe(0);
});

it('keeps the old file and records a failure when the download fails', function (): void {
    frImported();
    $events = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$events): void {
        $events[] = $event;
    });

    $result = frSync(['fileSize' => 2000], file: static fn (): mixed => Http::response('Gone', 500));

    $asset = frFresh();
    expect($result)->toBe('failed')
        ->and(frContents())->toBe(bimImage())
        ->and($asset->get(AssetImporter::FILE_KEY))->toBe('size:1000')
        ->and($asset->get(AssetSynchronizer::RECORD_KEY))->toMatchArray(['result' => 'failed', 'modified' => null])
        ->and(bimTemporaryFiles())->toBe([])
        ->and($events)->toHaveCount(1)
        ->and($events[0]->level)->toBe('warning')
        ->and($events[0]->context)->toMatchArray(['container' => 'bynder', 'path' => 'bynder/campus-aerial.pdf', 'bynder_id' => 'A1B2C3D4-0000-4000-8000-000000000001'])
        ->and($events[0]->context)->toHaveKey('reason');
});

it('tries again on the next run after a failure', function (): void {
    frImported();
    expect(frSync(['fileSize' => 2000], file: static fn (): mixed => Http::response('Gone', 500)))->toBe('failed');

    expect(frSync(['fileSize' => 2000]))->toBe('replaced')
        ->and(frContents())->toBe(frNewFile());
});

it('checks the download host as an import does', function (): void {
    frImported();

    $result = frSync(['fileSize' => 2000], 'https://10.0.0.1/originals/campus.pdf');

    expect($result)->toBe('failed')
        ->and(bimRequests('10.0.0.1'))->toBe([])
        ->and(frContents())->toBe(bimImage());
});

it("brings in no file of another type than the asset's", function (): void {
    frImported();

    $result = frSync(['fileSize' => 2000], 'https://files.example.test/originals/campus.jpg');

    expect($result)->toBe('failed')
        ->and(bimRequests('campus.jpg'))->toBe([])
        ->and(frContents())->toBe(bimImage());
});

it('takes the current size for an asset imported before sizes were recorded, downloading nothing', function (): void {
    frImported([]);
    $from = frSent();

    $result = frSync(['fileSize' => 2000]);

    expect($result)->toBe('updated')
        ->and(frDownloadsSince($from))->toBe(0)
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('size:2000');
});

it("tells a file by the derivative URL, or the original's file version or size", function (?string $derivative, array $data, ?string $fingerprint): void {
    $media = Media::fromArray(['id' => 'A1', ...$data], '/api/v4/media/A1/');

    expect(BynderSource::fingerprint($media, $derivative))->toBe($fingerprint);
})->with([
    'the original, by size' => [null, ['fileSize' => 1234], 'size:1234'],
    'a size sent as a string' => [null, ['fileSize' => '1234'], 'size:1234'],
    'the original, with no size' => [null, [], null],
    'a derivative, by its URL' => ['webimage', ['thumbnails' => ['webimage' => 'https://cdn.example.test/web.jpg'], 'fileSize' => 1234], 'url:https://cdn.example.test/web.jpg'],
    'a derivative Bynder does not list' => ['webimage', ['fileSize' => 1234], null],
    'the original, by its file version over its size' => [null, ['fileSize' => 1234, 'mediaItems' => [['id' => 'V2', 'type' => 'original', 'active' => 1]]], 'item:V2'],
    'a derivative, by its URL whatever the file version' => ['webimage', ['thumbnails' => ['webimage' => 'https://cdn.example.test/web.jpg'], 'mediaItems' => [['id' => 'V2', 'type' => 'original', 'active' => 1]]], 'url:https://cdn.example.test/web.jpg'],
]);

it("counts a replaced file in the command's summary", function (): void {
    frImported();
    frServe(['dateModified' => '2026-03-01T00:00:00Z', 'fileSize' => 2000], file: static fn (): mixed => Http::response(frNewFile()));

    $pending = test()->artisan('aether-bynder:sync');
    if (! $pending instanceof PendingCommand) {
        throw new RuntimeException('Artisan ran without a pending command to expect against.');
    }

    $pending->expectsOutputToContain('Synced 1 imported assets: 0 updated, 1 with a new file, 0 unchanged')->assertSuccessful()->run();
    expect(File::get(bimRoot().'/disk/bynder/campus-aerial.pdf'))->toBe(frNewFile());
});

/**
 * Bynder's file versions with one active original.
 *
 * @param  string  $id  The active original's id.
 * @return list<array<string, mixed>> The versions.
 */
function frVersions(string $id): array
{
    return [['id' => 'V0', 'type' => 'original', 'active' => 0], ['id' => $id, 'type' => 'original', 'active' => 1]];
}

it('brings in an original replaced with a file of the same size, by its file version', function (): void {
    frImported(['fileSize' => 1000, 'mediaItems' => frVersions('V1')]);
    expect(frFresh()->get(AssetImporter::FILE_KEY))->toBe('item:V1');

    $result = frSync(['fileSize' => 1000, 'mediaItems' => frVersions('V2')]);

    expect($result)->toBe('replaced')
        ->and(frContents())->toBe(frNewFile())
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('item:V2');
});

it('downloads nothing when the file version did not change, whatever the size', function (): void {
    frImported(['fileSize' => 1000, 'mediaItems' => frVersions('V1')]);
    $from = frSent();

    $result = frSync(['fileSize' => 2000, 'mediaItems' => frVersions('V1')]);

    expect($result)->toBe('updated')
        ->and(frDownloadsSince($from))->toBe(0)
        ->and(frContents())->toBe(bimImage());
});

it('takes the file version for an asset recorded by size, downloading nothing', function (): void {
    frImported();
    $from = frSent();

    $result = frSync(['fileSize' => 1000, 'mediaItems' => frVersions('V1')]);

    expect($result)->toBe('updated')
        ->and(frDownloadsSince($from))->toBe(0)
        ->and(frContents())->toBe(bimImage())
        ->and(frFresh()->get(AssetImporter::FILE_KEY))->toBe('item:V1');
});
