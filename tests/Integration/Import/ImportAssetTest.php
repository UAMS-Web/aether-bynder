<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Statamic\Assets\AssetContainer;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Stache;
use Statamic\Listeners\ClearAssetGlideCache;
use Statamic\Listeners\GeneratePresetImageManipulations;
use Statamic\Listeners\UpdateAssetReferences;
use Statamic\Search\UpdateItemIndexes;
use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Import\HostResolver;
use UAMSWeb\Aether\Bynder\Import\ImportAsset;
use UAMSWeb\Aether\Bynder\Import\ImportFailed;
use UAMSWeb\Aether\Bynder\Import\ImportSource;
use UAMSWeb\Aether\Bynder\Import\ImportStatuses;
use UAMSWeb\Aether\Bynder\Import\SourceFile;
use UAMSWeb\Aether\Bynder\Tests\Fixtures\FixedHostResolver;

/**
 * The queued import job records its outcome, and the Control Panel starts an
 * import and reports its status (UAMS-Web/aether-bynder#7). Every request is
 * faked, and each test has its own container directory and disk.
 *
 * @command  vendor/bin/pest tests/Integration/Import/ImportAssetTest.php
 */
beforeEach(function (): void {
    // Refuse any request a test does not fake, record waits and let them move the clock, so a lock wait always ends, and hold the Stache, locks and statuses in a fresh array cache
    Http::preventStrayRequests();
    Sleep::fake(syncWithCarbon: true);
    config()->set('cache.default', 'array');
    Cache::flush();

    // Resolve every download host to a public address, without a DNS lookup
    app()->instance(HostResolver::class, new FixedHostResolver);

    // Give this test its own container store and disk
    $root = sys_get_temp_dir().'/aether-bynder-job-'.uniqid('', true);
    File::ensureDirectoryExists($root.'/containers');
    File::ensureDirectoryExists($root.'/disk');
    test()->jobRoot = $root;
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

    // Connect with a permanent token to a fake portal, saving into the container's root
    config()->set('aether-bynder', [
        'domain' => 'portal.example.test',
        'client_id' => null,
        'client_secret' => null,
        'permanent_token' => 'permanent-token-value',
        'container' => 'bynder',
        'folder' => null,
        'derivative' => null,
        'retries' => 0,
        'backoff_ms' => 100,
    ]);
});

afterEach(function (): void {
    // Remove this test's directories
    $root = test()->jobRoot ?? null;
    if (is_string($root)) {
        File::deleteDirectory($root);
    }
});

/**
 * Fake Bynder answering the asset, its download location and a PDF, which
 * Statamic stores without an image driver.
 */
function bijFakeBynder(): void
{
    $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/media.json'), true, flags: JSON_THROW_ON_ERROR);
    Http::fake([
        'portal.example.test/api/v4/media/*/download/' => Http::response(['s3_file' => 'https://files.example.test/o/campus.pdf']),
        'portal.example.test/api/v4/media/*' => Http::response(is_array($decoded) ? $decoded : []),
        'files.example.test/*' => Http::response("%PDF-1.4\n%bynder test file\n"),
    ]);
}

/**
 * A Control Panel user: super, or holding the given permissions.
 *
 * @param  array<array-key, mixed>|null  $permissions  The permissions, or null for a super user.
 * @return FileUser The user.
 */
function bijUser(?array $permissions = null): FileUser
{
    // Build the user one call at a time, since the fluent setters return mixed; listed permissions stand in for roles
    $user = $permissions === null ? new FileUser : new class($permissions) extends FileUser
    {
        /**
         * @param  array<array-key, mixed>  $granted  The permissions the user holds.
         */
        public function __construct(private readonly array $granted) {}

        /**
         * The permissions the user holds.
         *
         * @return Collection<array-key, mixed> The permissions.
         */
        #[Override]
        public function permissions()
        {
            return collect($this->granted);
        }
    };
    $user->id('bynder-importer');
    $user->email('importer@example.test');
    if ($permissions === null) {
        $user->makeSuper();
    }

    return $user;
}

/**
 * A Control Panel route's URL.
 *
 * @param  string  $name  The route's name.
 * @param  array<string, string>  $parameters  The route's parameters.
 * @return string The URL.
 */
function bijUrl(string $name, array $parameters = []): string
{
    $url = cp_route($name, $parameters);

    return is_string($url) ? $url : '';
}

/**
 * Start an import through the Control Panel.
 *
 * @param  array<array-key, mixed>  $body  The request body.
 * @param  ?FileUser  $user  The user, or a super user.
 * @return TestResponse<JsonResponse> The response.
 */
function bijStart(array $body, ?FileUser $user = null): TestResponse
{
    return test()->actingAs($user ?? bijUser())->postJson(bijUrl('utilities.bynder.imports.store'), $body);
}

it('runs the import and records the asset it produced', function (): void {
    // Run the job
    bijFakeBynder();
    new ImportAsset('import-1', 'A1B2C3D4-0000-4000-8000-000000000001')->handle(app(AssetImporter::class), app(ImportStatuses::class));

    // Expect the status to name the new asset
    $status = app(ImportStatuses::class)->get('import-1');
    expect($status)->toMatchArray([
        'state' => 'imported',
        'bynderId' => 'A1B2C3D4-0000-4000-8000-000000000001',
        'assetId' => 'bynder::campus-aerial.pdf',
        'path' => 'campus-aerial.pdf',
        'url' => '/bynder-test/campus-aerial.pdf',
        'created' => true,
        'preview' => ['id' => 'bynder::campus-aerial.pdf', 'basename' => 'campus-aerial.pdf', 'isImage' => false, 'thumbnail' => null],
    ]);
});

it('records an asset already imported as not created', function (): void {
    // Run the job twice
    bijFakeBynder();
    new ImportAsset('import-1', 'A1B2C3D4-0000-4000-8000-000000000001')->handle(app(AssetImporter::class), app(ImportStatuses::class));
    new ImportAsset('import-2', 'A1B2C3D4-0000-4000-8000-000000000001')->handle(app(AssetImporter::class), app(ImportStatuses::class));

    // Expect the second status to name the same asset, not created
    expect(app(ImportStatuses::class)->get('import-2'))->toMatchArray(['state' => 'imported', 'assetId' => 'bynder::campus-aerial.pdf', 'created' => false]);
});

it('records the running state while the import runs', function (): void {
    // Read the status from inside the import, through a stand-in source that then fails
    $source = new class implements ImportSource
    {
        /** @var ?array<string, mixed> */
        public ?array $seen = null;

        public function describe(string $bynderId): SourceFile
        {
            $this->seen = app(ImportStatuses::class)->get('import-1');

            throw ImportFailed::noExtension($bynderId);
        }
    };
    app()->instance(ImportSource::class, $source);

    // Run the job
    new ImportAsset('import-1', 'A1')->handle(app(AssetImporter::class), app(ImportStatuses::class));

    // Expect it running then, and failed now
    expect($source->seen)->toBe(['state' => 'running', 'bynderId' => 'A1'])
        ->and(app(ImportStatuses::class)->get('import-1')['state'] ?? null)->toBe('failed');
});

it('records the failure an import explains, and logs it', function (): void {
    // Record every log line, and name no container
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->level.': '.$event->message;
    });
    config()->set('aether-bynder.container');
    Http::fake();

    // Run the job
    new ImportAsset('import-1', 'A1')->handle(app(AssetImporter::class), app(ImportStatuses::class));

    // Expect the import's own message, and the warning
    expect(app(ImportStatuses::class)->get('import-1'))->toBe([
        'state' => 'failed',
        'bynderId' => 'A1',
        'message' => 'No asset container is set for Bynder imports. Set BYNDER_CONTAINER to the handle of one.',
    ])
        ->and($lines)->toBe(['warning: Bynder import failed: No asset container is set for Bynder imports. Set BYNDER_CONTAINER to the handle of one.']);
});

it('records a Bynder or settings failure with a message that names no setting, and logs the reason', function (): void {
    // Record every log line, and answer the asset with not found
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->level.': '.$event->message;
    });
    Http::fake(['portal.example.test/*' => Http::response([], 404)]);

    // Run the job
    new ImportAsset('import-1', 'A1')->handle(app(AssetImporter::class), app(ImportStatuses::class));

    // Expect the general message, and the reason in the warning
    expect(app(ImportStatuses::class)->get('import-1'))->toBe([
        'state' => 'failed',
        'bynderId' => 'A1',
        'message' => 'Bynder could not provide this asset, so nothing was saved. The log has the details.',
    ])
        ->and($lines)->toHaveCount(1)
        ->and($lines[0])->toStartWith('warning: Bynder import failed: ')
        ->and($lines[0])->toContain('api/v4/media/A1/');
});

it('records an unexpected failure without its details', function (): void {
    // Report a failure the job did not handle
    new ImportAsset('import-1', 'A1')->failed(new RuntimeException('disk exploded at /secret/path'));

    // Expect the general message only
    expect(app(ImportStatuses::class)->get('import-1'))->toBe([
        'state' => 'failed',
        'bynderId' => 'A1',
        'message' => 'The import stopped unexpectedly. The log has the details.',
    ]);
});

it('runs once', function (): void {
    expect(new ImportAsset('import-1', 'A1')->tries())->toBe(1);
});

it('may run as long as the importer allows', function (): void {
    // Read the job's time limit
    $timeout = new ReflectionClass(ImportAsset::class)->getAttributes(Timeout::class)[0]->newInstance();

    // Expect nine minutes
    expect($timeout->timeout)->toBe(540)
        ->and(AssetImporter::JOB_TIMEOUT)->toBe(540);
});

it('records an id of dots as invalid', function (): void {
    // Run the job for an id no Bynder asset has
    Http::fake();
    new ImportAsset('import-1', '..')->handle(app(AssetImporter::class), app(ImportStatuses::class));

    // Expect the import's own message
    expect(app(ImportStatuses::class)->get('import-1'))->toBe(['state' => 'failed', 'bynderId' => '..', 'message' => 'The Bynder asset id .. is not valid.']);
    Http::assertNothingSent();
});

it('queues an import and reports it as queued', function (): void {
    // Start an import
    Queue::fake();
    $response = bijStart(['id' => '  A1B2  ']);

    // Expect the import's id and status URL, the job queued with the trimmed id, and the status queued
    $response->assertStatus(202);

    $id = $response->json('id');
    expect($id)->toBeString()
        ->and(Str::isUuid(is_string($id) ? $id : ''))->toBeTrue()
        ->and($response->json('status'))->toBe(bijUrl('utilities.bynder.imports.show', ['import' => is_string($id) ? $id : '']))
        ->and(app(ImportStatuses::class)->get(is_string($id) ? $id : ''))->toBe(['state' => 'queued', 'bynderId' => 'A1B2']);
    Queue::assertPushed(ImportAsset::class, fn (ImportAsset $job): bool => $job->importId === $id && $job->bynderId === 'A1B2');
});

it('reports a finished import through the status route', function (): void {
    // Start an import that runs at once
    config()->set('queue.default', 'sync');
    bijFakeBynder();
    $start = bijStart(['id' => 'A1B2C3D4-0000-4000-8000-000000000001']);
    $status = $start->json('status');

    // Read its status
    $response = test()->actingAs(bijUser())->getJson(is_string($status) ? $status : '');

    // Expect the asset
    $response->assertOk()->assertJson(['state' => 'imported', 'path' => 'campus-aerial.pdf', 'created' => true]);
});

it('answers an unknown import with not found', function (): void {
    // Read a status nobody started
    $response = test()->actingAs(bijUser())->getJson(bijUrl('utilities.bynder.imports.show', ['import' => 'unknown']));

    // Expect not found, with a message
    $response->assertNotFound()->assertExactJson(['message' => 'No import with this id is known.']);
});

it('refuses an import without an id', function (array $body): void {
    // Start an import without a usable id
    Queue::fake();
    $response = bijStart($body);

    // Expect a validation error, and nothing queued
    $response->assertUnprocessable()->assertJsonValidationErrors('id');
    Queue::assertNothingPushed();
})->with([
    'missing' => [[]],
    'not a string' => [['id' => ['A1']]],
    'too long' => [['id' => str_repeat('a', 256)]],
]);

it('refuses an import without a container that exists', function (?string $container): void {
    // Name no container, or one that does not exist
    config()->set('aether-bynder.container', $container);
    Queue::fake();
    $response = bijStart(['id' => 'A1']);

    // Expect the message, and nothing queued
    $response->assertUnprocessable()->assertExactJson(['message' => 'No asset container is set up for Bynder imports.']);
    Queue::assertNothingPushed();
})->with(['none set' => [null], 'unknown' => ['missing']]);

it('requires permission to upload to the container', function (array $permissions, int $status): void {
    // Start an import as a user with only these permissions
    Queue::fake();
    $response = bijStart(['id' => 'A1'], bijUser($permissions));

    // Expect the answer, and a job only when allowed
    $response->assertStatus($status);
    Queue::assertPushed(ImportAsset::class, $status === 202 ? 1 : 0);
})->with([
    'the utility and the upload' => [['access cp', 'access bynder utility', 'upload bynder assets'], 202],
    'the utility only' => [['access cp', 'access bynder utility'], 403],
]);

it('serves the routes only to users who may open the utility', function (string $method, string $route): void {
    // Visit as a user with no permission
    Queue::fake();
    $url = bijUrl($route, ['import' => 'unknown']);
    $response = test()->actingAs(bijUser(['access cp']))->json($method, $url, ['id' => 'A1']);

    // Expect the Control Panel's refusal, and nothing queued
    expect($response->status())->toBeIn([302, 403]);
    Queue::assertNothingPushed();
})->with([
    'start' => ['POST', 'utilities.bynder.imports.store'],
    'status' => ['GET', 'utilities.bynder.imports.show'],
]);

it('keeps a status for a day', function (): void {
    // Record a status, and wait to the second before the day is out
    test()->freezeTime();
    app(ImportStatuses::class)->queued('import-1', 'A1');
    test()->travel(86399)->seconds();
    $kept = app(ImportStatuses::class)->get('import-1');
    test()->travel(1)->seconds();

    // Expect it kept until then, and gone at the day's end
    expect($kept)->toBe(['state' => 'queued', 'bynderId' => 'A1'])
        ->and(app(ImportStatuses::class)->get('import-1'))->toBeNull();
});

it('keeps a status under its own key, and reads none from a value that is not one', function (): void {
    // Record a status, then cache something else under another import's key
    app(ImportStatuses::class)->queued('import-1', 'A1');
    Cache::put('aether-bynder.import-status.import-2', 'not a status', 60);

    // Expect the first under its key, and no status for the second
    expect(Cache::get('aether-bynder.import-status.import-1'))->toBe(['state' => 'queued', 'bynderId' => 'A1'])
        ->and(app(ImportStatuses::class)->get('import-2'))->toBeNull();
});

it('imports through a database queue and a worker, as a site runs it', function (): void {
    // Queue on the database, in a jobs table of its own
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 600]);
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    // Start an import, and read what was queued
    bijFakeBynder();
    $start = bijStart(['id' => 'A1B2C3D4-0000-4000-8000-000000000001']);
    $id = $start->json('id');
    $queued = DB::table('jobs')->value('payload');
    $payload = json_decode(is_string($queued) ? $queued : '', true);

    // Run one job as a worker does
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

    // Read what is left: the listeners Statamic queues on its asset events
    $left = DB::table('jobs')->pluck('payload')->map(static function (mixed $queued): mixed {
        $decoded = json_decode(is_string($queued) ? $queued : '', true);

        return is_array($decoded) ? $decoded['displayName'] ?? null : null;
    })->all();

    // Expect the job queued with its limits, run, Statamic's upload listeners queued, and the asset imported
    expect(is_array($payload) ? [$payload['maxTries'] ?? null, $payload['timeout'] ?? null] : null)->toBe([1, 540])
        ->and($left)->toEqualCanonicalizing([
            ClearAssetGlideCache::class,
            UpdateAssetReferences::class,
            UpdateItemIndexes::class,
            GeneratePresetImageManipulations::class,
        ])
        ->and(app(ImportStatuses::class)->get(is_string($id) ? $id : ''))->toMatchArray(['state' => 'imported', 'path' => 'campus-aerial.pdf', 'created' => true]);
});
