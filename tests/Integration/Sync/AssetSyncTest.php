<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\Asset as Assets;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Mapping\AltAndCredit;
use UAMSWeb\Aether\Bynder\Mapping\MetadataMapper;
use UAMSWeb\Aether\Bynder\ServiceProvider;
use UAMSWeb\Aether\Bynder\Sync\AssetSynchronizer;
use UAMSWeb\Aether\Bynder\Sync\SyncAsset;

/**
 * Imported assets are kept current with Bynder: a changed record is mapped
 * again without overwriting an editor's value, an unchanged one is left
 * alone, and a withdrawn or archived one is recorded and kept; the command,
 * the queued job, the webhook and the schedule drive it
 * (UAMS-Web/aether-bynder#12). Every request is faked, and each test has its
 * own container directory and disk.
 *
 * @command  vendor/bin/pest tests/Integration/Sync/AssetSyncTest.php
 */
beforeEach(function (): void {
    // Refuse any request a test does not fake, and hold the Stache in a fresh array cache
    Http::preventStrayRequests();
    config()->set('cache.default', 'array');
    Cache::flush();

    // Give this test its own container store and disk, with a blueprint the mapping fills
    $root = sys_get_temp_dir().'/aether-bynder-sync-'.uniqid('', true);
    File::ensureDirectoryExists($root.'/containers');
    File::ensureDirectoryExists($root.'/disk');
    test()->syncRoot = $root;
    $store = Stache::store('asset-containers');
    if ($store instanceof Store) {
        $store->directory($root.'/containers');
    }

    Blueprint::setDirectories(['default' => $root.'/blueprints']);
    $blueprint = Blueprint::make('bynder');
    $blueprint->setNamespace('assets');
    $blueprint->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'caption', 'field' => ['type' => 'textarea']],
    ]]);
    $blueprint->save();

    config()->set('filesystems.disks.sync-test', ['driver' => 'local', 'root' => $root.'/disk', 'url' => '/sync-test']);
    $container = AssetContainers::make('bynder');
    if ($container instanceof AssetContainer) {
        $container->disk('sync-test');
        $container->save();
    }

    // Connect with a permanent token to a fake portal, mapping the name and the description
    config()->set('aether-bynder.domain', 'portal.example.test');
    config()->set('aether-bynder.permanent_token', 'permanent-token-value');
    config()->set('aether-bynder.retries', 0);
    config()->set('aether-bynder.mapping', ['title' => 'name', 'caption' => 'description']);
    config()->set('aether-bynder.container_mappings', []);
    config()->set('aether-bynder.webhook_secret', 'webhook-secret-value');
    Date::setTestNow('2026-12-25T10:00:00Z');
});

afterEach(function (): void {
    // Remove this test's directories
    Date::setTestNow();
    $root = test()->syncRoot ?? null;
    if (is_string($root)) {
        File::deleteDirectory($root);
    }
});

/**
 * Save an imported asset, as an import leaves it.
 *
 * @param  string  $path  Its path.
 * @param  string  $bynderId  The Bynder id it was imported from.
 * @param  array<string, mixed>  $data  Other values it holds.
 * @return Asset The asset.
 */
function syncImported(string $path = 'campus.jpg', string $bynderId = 'A1B2C3D4-0000-4000-8000-000000000001', array $data = []): Asset
{
    $container = AssetContainers::find('bynder');
    if (! $container instanceof AssetContainer) {
        throw new RuntimeException('The test container is missing.');
    }

    File::put(test()->syncRoot.'/disk/'.$path, 'image');
    $asset = $container->makeAsset($path);
    $asset->set(AssetImporter::ID_KEY, $bynderId);
    foreach ($data as $key => $value) {
        $asset->set($key, $value);
    }

    $asset->save();

    return $asset;
}

/**
 * The asset as stored now, read afresh.
 *
 * @param  string  $path  Its path.
 * @return Asset The asset.
 */
function syncFresh(string $path = 'campus.jpg'): Asset
{
    Stache::clear();
    $asset = Assets::find('bynder::'.$path);
    if (! $asset instanceof Asset) {
        throw new RuntimeException("The asset {$path} is missing.");
    }

    return $asset;
}

/**
 * Answer the Bynder media request for each id: the fixture changed as asked, or a status.
 *
 * @param  array<string, array<string, mixed>|int>  $answers  The changes, or an HTTP status, keyed by Bynder id.
 */
function syncFakeBynder(array $answers): void
{
    $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/media.json'), true, flags: JSON_THROW_ON_ERROR);
    $fixture = is_array($decoded) ? $decoded : [];

    Http::fake(static function (Request $request) use ($answers, $fixture) {
        foreach ($answers as $id => $answer) {
            if (str_contains($request->url(), '/api/v4/media/'.$id)) {
                return is_int($answer) ? Http::response(['message' => 'No.'], $answer) : Http::response(array_replace($fixture, ['id' => $id], $answer));
            }
        }

        return Http::response(['message' => 'Unexpected.'], 500);
    });
}

/**
 * Run an Artisan command under test.
 *
 * @param  string  $command  The command.
 * @param  array<string, mixed>  $parameters  Its arguments and options.
 * @return PendingCommand The pending command, to set expectations on.
 */
function syncArtisan(string $command, array $parameters = []): PendingCommand
{
    $pending = test()->artisan($command, $parameters);
    if (! $pending instanceof PendingCommand) {
        throw new RuntimeException('Artisan ran without a pending command to expect against.');
    }

    return $pending;
}

/**
 * How many media requests were sent.
 *
 * @return int The count.
 */
function syncRequests(): int
{
    return Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/api/v4/media/'))->count();
}

it('maps a changed asset again and records the sync', function (): void {
    syncImported();
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => ['name' => 'Campus aerial, 2026']]);

    $result = app(AssetSynchronizer::class)->sync(syncFresh());

    $asset = syncFresh();
    expect($result)->toBe('updated')
        ->and($asset->get('title'))->toBe('Campus aerial, 2026')
        ->and($asset->get('caption'))->toBe('The campus from the north.')
        ->and($asset->get(AssetSynchronizer::RECORD_KEY))->toBe(['synced_at' => '2026-12-25T10:00:00+00:00', 'modified' => '2026-02-03T04:05:06Z', 'result' => 'updated']);
});

it('leaves an asset alone, and saves nothing, when Bynder has not changed it since', function (): void {
    syncImported();
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => []]);
    app(AssetSynchronizer::class)->sync(syncFresh());
    $first = File::get(test()->syncRoot.'/disk/.meta/campus.jpg.yaml');

    // Sync again an hour later
    Date::setTestNow('2026-12-25T11:00:00Z');
    $result = app(AssetSynchronizer::class)->sync(syncFresh());

    expect($result)->toBe('unchanged')
        ->and(File::get(test()->syncRoot.'/disk/.meta/campus.jpg.yaml'))->toBe($first);
});

it('maps an unchanged asset again when forced', function (): void {
    syncImported(data: [AssetSynchronizer::RECORD_KEY => ['synced_at' => '2026-12-24T10:00:00+00:00', 'modified' => '2026-02-03T04:05:06Z', 'result' => 'updated']]);
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => []]);

    $result = app(AssetSynchronizer::class)->sync(syncFresh(), true);

    expect($result)->toBe('updated')
        ->and(syncFresh()->get('title'))->toBe('Campus aerial')
        ->and(AssetSynchronizer::record(syncFresh())['synced_at'])->toBe('2026-12-25T10:00:00+00:00');
});

it('keeps a value an editor changed in Statamic', function (): void {
    // Import with the mapped values, then have an editor rewrite the title
    $mapped = ['title' => 'Campus aerial', 'caption' => 'The campus from the north.'];
    syncImported(data: [...$mapped, 'title' => 'Our campus from the air', MetadataMapper::MAPPED_KEY => $mapped]);
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => ['name' => 'Campus aerial, 2026', 'description' => 'Seen from the north.', 'dateModified' => '2026-12-20T00:00:00Z']]);

    app(AssetSynchronizer::class)->sync(syncFresh());

    expect(syncFresh()->get('title'))->toBe('Our campus from the air')
        ->and(syncFresh()->get('caption'))->toBe('Seen from the north.');
});

it('fills the alt text and credit by their own rules, not the mapping, flagging a fallback or an empty field', function (?string $fallback, ?string $alt): void {
    // Give the blueprint alt text and credit fields, and map the alt field to the name as well
    $blueprint = Blueprint::find('assets/bynder');
    if ($blueprint === null) {
        throw new RuntimeException('The test blueprint is missing.');
    }

    $blueprint->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'alt', 'field' => ['type' => 'text']],
        ['handle' => 'credit', 'field' => ['type' => 'text']],
    ]]);
    $blueprint->save();

    config()->set('aether-bynder.mapping', ['title' => 'name', 'alt' => 'name']);
    config()->set('aether-bynder.alt', ['field' => 'alt', 'source' => null, 'fallback' => $fallback]);
    syncImported();
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => []]);

    app(AssetSynchronizer::class)->sync(syncFresh());

    $asset = syncFresh();
    expect($asset->get('alt'))->toBe($alt)
        ->and($asset->get('credit'))->toBe('2026 UAMS')
        ->and($asset->get(AltAndCredit::REVIEW_KEY))->toBe(['alt']);
})->with([
    'the fallback description' => ['description', 'The campus from the north.'],
    'no fallback, leaving the field empty' => [null, null],
]);

it('records a withdrawn asset, keeps it and its file, and saves only once', function (): void {
    syncImported(data: ['title' => 'Campus aerial']);
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => 404]);

    $result = app(AssetSynchronizer::class)->sync(syncFresh());
    $first = File::get(test()->syncRoot.'/disk/.meta/campus.jpg.yaml');
    Date::setTestNow('2026-12-25T11:00:00Z');
    $again = app(AssetSynchronizer::class)->sync(syncFresh());

    expect($result)->toBe('withdrawn')
        ->and($again)->toBe('withdrawn')
        ->and(File::exists(test()->syncRoot.'/disk/campus.jpg'))->toBeTrue()
        ->and(syncFresh()->get('title'))->toBe('Campus aerial')
        ->and(AssetSynchronizer::record(syncFresh()))->toBe(['synced_at' => '2026-12-25T10:00:00+00:00', 'modified' => null, 'result' => 'withdrawn'])
        ->and(File::get(test()->syncRoot.'/disk/.meta/campus.jpg.yaml'))->toBe($first);
});

it('records an archived asset and leaves its fields as they are', function (): void {
    syncImported(data: ['title' => 'Campus aerial']);
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => ['archive' => 1, 'name' => 'Old campus']]);

    $result = app(AssetSynchronizer::class)->sync(syncFresh());

    expect($result)->toBe('archived')
        ->and(syncFresh()->get('title'))->toBe('Campus aerial')
        ->and(AssetSynchronizer::record(syncFresh())['result'])->toBe('archived');
});

it('maps an asset again once Bynder restores it', function (): void {
    syncImported(data: [AssetSynchronizer::RECORD_KEY => ['synced_at' => '2026-12-24T10:00:00+00:00', 'modified' => '2026-02-03T04:05:06Z', 'result' => 'archived']]);
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => []]);

    expect(app(AssetSynchronizer::class)->sync(syncFresh()))->toBe('updated')
        ->and(syncFresh()->get('title'))->toBe('Campus aerial');
});

it('records and logs a failed request, keeping the asset as it was', function (): void {
    Event::fake([MessageLogged::class]);
    syncImported(data: ['title' => 'Campus aerial']);
    syncFakeBynder(['A1B2C3D4-0000-4000-8000-000000000001' => 500]);

    $result = app(AssetSynchronizer::class)->sync(syncFresh());

    $warnings = collect(Event::dispatched(MessageLogged::class))->map(fn (mixed $call): mixed => is_array($call) ? $call[0] ?? null : null)
        ->filter(fn (mixed $event): bool => $event instanceof MessageLogged && $event->level === 'warning')->values();
    expect($result)->toBe('failed')
        ->and(syncFresh()->get('title'))->toBe('Campus aerial')
        ->and(AssetSynchronizer::record(syncFresh())['result'])->toBe('failed')
        ->and($warnings)->toHaveCount(1)
        ->and(array_keys($warnings[0]->context))->toBe(['container', 'path', 'bynder_id', 'reason'])
        ->and($warnings[0]->context)->toMatchArray(['container' => 'bynder', 'path' => 'campus.jpg', 'bynder_id' => 'A1B2C3D4-0000-4000-8000-000000000001'])
        ->and($warnings[0]->context['reason'])->toBeString()->not->toBe('');
});

it('reads an unknown or malformed record as never synced', function (mixed $stored): void {
    syncImported(data: [AssetSynchronizer::RECORD_KEY => $stored]);

    expect(AssetSynchronizer::record(syncFresh()))->toBe(['synced_at' => null, 'modified' => null, 'result' => null]);
})->with([
    'not a list' => ['yesterday'],
    'an unknown result' => [['result' => 'deleted', 'synced_at' => 3, 'modified' => []]],
]);

it('finds the imported assets, all or by Bynder id, in path order', function (): void {
    // Put a file that was not imported on the disk first, so the container lists it beside the imports
    File::put(test()->syncRoot.'/disk/local.jpg', 'image');
    expect(Assets::find('bynder::local.jpg'))->toBeInstanceOf(Asset::class);
    syncImported('b.jpg', 'B-ID');
    syncImported('a.jpg', 'A-ID');

    $paths = fn (array $assets): array => array_map(fn (mixed $asset): mixed => $asset instanceof Asset ? $asset->path() : null, $assets);
    expect($paths(AssetSynchronizer::imported()))->toBe(['a.jpg', 'b.jpg'])
        ->and($paths(AssetSynchronizer::imported(['B-ID'])))->toBe(['b.jpg']);
});

it('syncs every imported asset from the command, reporting each result, and is safe to run twice', function (): void {
    syncImported('a.jpg', 'A-ID');
    syncImported('b.jpg', 'B-ID');
    syncImported('c.jpg', 'C-ID');
    syncFakeBynder(['A-ID' => [], 'B-ID' => 404, 'C-ID' => ['archive' => 1]]);

    syncArtisan('aether-bynder:sync')
        ->expectsOutputToContain('Synced 3 imported assets: 1 updated, 0 with a new file, 0 unchanged, 1 withdrawn, 1 archived, 0 failed.')
        ->assertSuccessful();
    syncArtisan('aether-bynder:sync')
        ->expectsOutputToContain('Synced 3 imported assets: 0 updated, 0 with a new file, 1 unchanged, 1 withdrawn, 1 archived, 0 failed.')
        ->assertSuccessful();
});

it('syncs only the ids given to the command, forced when asked', function (): void {
    syncImported('a.jpg', 'A-ID', [AssetSynchronizer::RECORD_KEY => ['synced_at' => '2026-12-24T10:00:00+00:00', 'modified' => '2026-02-03T04:05:06Z', 'result' => 'updated']]);
    syncImported('b.jpg', 'B-ID');
    syncFakeBynder(['A-ID' => [], 'B-ID' => []]);

    syncArtisan('aether-bynder:sync', ['--id' => ['A-ID'], '--force' => true])
        ->expectsOutputToContain('Synced 1 imported assets: 1 updated, 0 with a new file, 0 unchanged')
        ->assertSuccessful();
    expect(syncRequests())->toBe(1);
});

it('syncs every imported asset when the only id given is blank', function (): void {
    syncImported('a.jpg', 'A-ID');
    syncImported('b.jpg', 'B-ID');
    syncFakeBynder(['A-ID' => [], 'B-ID' => []]);

    syncArtisan('aether-bynder:sync', ['--id' => ['']])
        ->expectsOutputToContain('Synced 2 imported assets: 2 updated')
        ->assertSuccessful();
});

it('fails the command when an asset fails to sync', function (): void {
    syncImported('a.jpg', 'A-ID');
    syncFakeBynder(['A-ID' => 500]);

    syncArtisan('aether-bynder:sync')
        ->expectsOutputToContain('0 updated, 0 with a new file, 0 unchanged, 0 withdrawn, 0 archived, 1 failed.')
        ->assertFailed();
});

it('fails the command, syncing nothing, when the connection is not configured', function (): void {
    syncImported('a.jpg', 'A-ID');
    config()->set('aether-bynder.domain');
    Http::fake();

    syncArtisan('aether-bynder:sync')->expectsOutputToContain('BYNDER_DOMAIN')->assertFailed();
    expect(syncRequests())->toBe(0);
});

it('syncs the assets of one Bynder id, forced, from the queued job', function (): void {
    syncImported('a.jpg', 'A-ID', [AssetSynchronizer::RECORD_KEY => ['synced_at' => '2026-12-24T10:00:00+00:00', 'modified' => '2026-02-03T04:05:06Z', 'result' => 'updated']]);
    syncImported('b.jpg', 'B-ID');
    syncFakeBynder(['A-ID' => [], 'B-ID' => []]);

    new SyncAsset('A-ID')->handle(app(AssetSynchronizer::class));

    expect(syncRequests())->toBe(1)
        ->and(AssetSynchronizer::record(syncFresh('a.jpg'))['synced_at'])->toBe('2026-12-25T10:00:00+00:00');
});

it('queues a sync for a webhook notice carrying the secret', function (array $headers, string $query, string $body): void {
    Bus::fake();

    $this->call('POST', '/!/aether-bynder/webhook'.$query, server: $headers, content: $body)->assertStatus(202)->assertExactJson(['message' => 'Sync queued.']);

    Bus::assertDispatched(SyncAsset::class, fn (SyncAsset $job): bool => $job->bynderId === 'A1B2C3D4-0000-4000-8000-000000000001');
})->with([
    'an SNS envelope, secret in the header' => [['HTTP_X_BYNDER_WEBHOOK_SECRET' => 'webhook-secret-value'], '', json_encode(['Type' => 'Notification', 'Message' => json_encode(['media_id' => 'A1B2C3D4-0000-4000-8000-000000000001'])], JSON_THROW_ON_ERROR)],
    'plain JSON, secret in the query' => [[], '?secret=webhook-secret-value', json_encode(['mediaId' => 'A1B2C3D4-0000-4000-8000-000000000001'], JSON_THROW_ON_ERROR)],
    'an id key' => [[], '?secret=webhook-secret-value', json_encode(['id' => 'A1B2C3D4-0000-4000-8000-000000000001'], JSON_THROW_ON_ERROR)],
]);

it('refuses a webhook notice without the right secret, and queues nothing', function (?string $configured, array $headers, string $query): void {
    Bus::fake();
    config()->set('aether-bynder.webhook_secret', $configured);

    $this->call('POST', '/!/aether-bynder/webhook'.$query, server: $headers, content: json_encode(['media_id' => 'A-ID'], JSON_THROW_ON_ERROR))->assertStatus(401)->assertExactJson(['message' => 'Unauthorized.']);

    Bus::assertNotDispatched(SyncAsset::class);
})->with([
    'no secret given' => ['webhook-secret-value', [], ''],
    'a wrong secret' => ['webhook-secret-value', ['HTTP_X_BYNDER_WEBHOOK_SECRET' => 'guess'], ''],
    'a wrong secret in the query' => ['webhook-secret-value', [], '?secret=guess'],
    'no secret configured' => [null, ['HTTP_X_BYNDER_WEBHOOK_SECRET' => ''], ''],
    'a blank secret configured' => ['   ', [], '?secret=%20%20%20'],
]);

it('refuses a webhook notice that names no asset', function (string $body): void {
    Bus::fake();

    $this->call('POST', '/!/aether-bynder/webhook?secret=webhook-secret-value', content: $body)->assertStatus(422)->assertExactJson(['message' => 'The notice names no Bynder asset.']);

    Bus::assertNotDispatched(SyncAsset::class);
})->with([
    'no body' => [''],
    'no id' => ['{"name":"Campus"}'],
    'an id that is not one' => ['{"media_id":"../../etc/passwd"}'],
    'an envelope whose message is not JSON' => ['{"Type":"Notification","Message":"changed"}'],
]);

it('runs the webhook without the CSRF check the Control Panel routes run', function (): void {
    // Resolve each route's middleware as the router does, groups expanded and exclusions applied
    $router = app('router');
    $middleware = function (string $name) use ($router): array {
        $route = $router->getRoutes()->getByName($name);
        if ($route === null) {
            throw new RuntimeException("No route is named {$name}.");
        }

        return $router->gatherRouteMiddleware($route);
    };

    // Count the CSRF check under any of its names: Laravel 13's own, or the older ones Testbench's kernel lists
    $csrf = fn (array $classes): int => count(array_filter($classes, fn (mixed $class): bool => is_string($class) && is_a($class, PreventRequestForgery::class, true)));

    expect($csrf($middleware('statamic.cp.utilities.bynder')))->toBe(1)
        ->and($csrf($middleware('statamic.aether-bynder.webhook')))->toBe(0)
        ->and($middleware('statamic.aether-bynder.webhook'))->toContain('Illuminate\\Routing\\Middleware\\ThrottleRequests:120,1');
});

it('logs a subscription confirmation without following it', function (): void {
    Bus::fake();
    Event::fake([MessageLogged::class]);
    Http::fake();

    $body = json_encode(['Type' => 'SubscriptionConfirmation', 'SubscribeURL' => 'https://sns.example.test/confirm?token=abc'], JSON_THROW_ON_ERROR);
    $this->call('POST', '/!/aether-bynder/webhook?secret=webhook-secret-value', content: $body)->assertStatus(202)->assertExactJson(['message' => 'Subscription confirmation logged.']);

    $notices = collect(Event::dispatched(MessageLogged::class))->map(fn (mixed $call): mixed => is_array($call) ? $call[0] ?? null : null)
        ->filter(fn (mixed $event): bool => $event instanceof MessageLogged && $event->level === 'notice')->values();
    expect($notices)->toHaveCount(1)
        ->and($notices[0]->context)->toBe(['subscribe_url' => 'https://sns.example.test/confirm?token=abc'])
        ->and(Http::recorded())->toHaveCount(0);
    Bus::assertNotDispatched(SyncAsset::class);
});

/**
 * The scheduled runs of the sync command.
 *
 * @return list<ScheduledEvent> The scheduled events.
 */
function syncScheduled(): array
{
    return array_values(array_filter(app(Schedule::class)->events(), fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'aether-bynder:sync')));
}

it('schedules the sync on the configured cron expression', function (): void {
    syncArtisan('schedule:list')->expectsOutputToContain('aether-bynder:sync')->assertSuccessful();

    expect(syncScheduled())->toHaveCount(1)
        ->and(syncScheduled()[0]->expression)->toBe('0 * * * *')
        ->and(syncScheduled()[0]->withoutOverlapping)->toBeTrue();
});

it('schedules nothing for an empty schedule, and logs one that is not a cron expression', function (mixed $configured, int $warnings): void {
    Event::fake([MessageLogged::class]);
    config()->set('aether-bynder.sync_schedule', $configured);
    $schedule = new Schedule;

    ServiceProvider::scheduleSync($schedule);

    $logged = collect(Event::dispatched(MessageLogged::class))->map(fn (mixed $call): mixed => is_array($call) ? $call[0] ?? null : null)
        ->filter(fn (mixed $event): bool => $event instanceof MessageLogged && $event->level === 'warning');
    expect($schedule->events())->toBe([])
        ->and($logged)->toHaveCount($warnings)
        ->and($logged->map(fn (MessageLogged $event): array => $event->context)->values()->all())->toBe($warnings === 1 ? [['schedule' => 'every hour']] : []);
})->with([
    'null' => [null, 0],
    'empty' => ['', 0],
    'blank' => ['   ', 0],
    'not a cron expression' => ['every hour', 1],
    'not text' => [60, 0],
]);

it('schedules a cron expression it is given, trimmed', function (): void {
    config()->set('aether-bynder.sync_schedule', ' */15 * * * * ');
    $schedule = new Schedule;

    ServiceProvider::scheduleSync($schedule);

    expect($schedule->events())->toHaveCount(1)
        ->and($schedule->events()[0]->expression)->toBe('*/15 * * * *');
});

it('lists each imported asset with its last sync in the Bynder utility', function (): void {
    syncImported('a.jpg', 'A-ID', [AssetSynchronizer::RECORD_KEY => ['synced_at' => '2026-12-24T10:00:00+00:00', 'modified' => null, 'result' => 'withdrawn']]);
    syncImported('b.jpg', 'B-ID');

    $user = new FileUser;
    $user->id('sync-admin');
    $user->email('sync-admin@example.test');
    $user->makeSuper();

    $url = cp_route('utilities.bynder');
    $page = $this->actingAs($user)->get(is_string($url) ? $url : '')->assertOk()->viewData('page');
    $props = is_array($page) ? $page['props'] ?? null : null;
    $html = is_array($props) && is_string($props['html'] ?? null) ? $props['html'] : '';

    expect(substr_count($html, 'data-sync-item'))->toBe(2)
        ->and($html)->toContain('data-sync-result="withdrawn"')
        ->and($html)->toContain('Withdrawn in Bynder')
        ->and($html)->toContain('2026-12-24T10:00:00+00:00')
        ->and($html)->toContain('data-sync-result="never"')
        ->and($html)->toContain('Not synced yet');
});
