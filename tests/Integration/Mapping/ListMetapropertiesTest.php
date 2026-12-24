<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;

require_once __DIR__.'/../Api/helpers.php';

/**
 * `aether-bynder:metaproperties` lists the portal's metaproperties with the
 * source a mapping names each by, and their options, and fails with Bynder's
 * reason when it cannot ask (UAMS-Web/aether-bynder#8).
 *
 * @command  vendor/bin/pest tests/Integration/Mapping/ListMetapropertiesTest.php
 */
/**
 * The listing command, ready for expectations.
 *
 * @return PendingCommand The pending command.
 */
function bmlCommand(): PendingCommand
{
    $command = test()->artisan('aether-bynder:metaproperties');
    if (! $command instanceof PendingCommand) {
        throw new RuntimeException('The command did not return a pending command.');
    }

    return $command;
}

beforeEach(function (): void {
    // Refuse any request a test does not fake, and connect to a fake portal
    Http::preventStrayRequests();
    config()->set('aether-bynder', [
        'domain' => 'portal.example.test',
        'client_id' => 'client-id-value',
        'client_secret' => 'client-secret-value',
        'permanent_token' => null,
        'retries' => 0,
        'backoff_ms' => 100,
    ]);
});

it("lists each metaproperty's source, label, type and options", function (): void {
    // Answer with the fixture
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/metaproperties/*' => Http::response(bynderFixture('metaproperties')),
    ]);

    // Expect a table row per metaproperty
    bmlCommand()
        ->expectsTable(['Source', 'Label', 'Type', 'Options'], [
            ['property:photographer', 'Photographer', 'text', ''],
            ['property:department', 'Department', 'select', "communications (Communications)\nmarketing (marketing)"],
            ['property:unnamed', 'unnamed', '', ''],
        ])
        ->assertSuccessful();
});

it('says so when the portal has no metaproperties', function (): void {
    // Answer with none
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/metaproperties/*' => Http::response([]),
    ]);

    // Expect the message, and no table after it
    $status = Artisan::call('aether-bynder:metaproperties');
    expect($status)->toBe(0)
        ->and(Artisan::output())->toContain('The portal has no metaproperties.')
        ->not->toContain('Source');
});

it("fails with Bynder's reason when Bynder refuses", function (): void {
    // Refuse the request
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/metaproperties/*' => Http::response(['message' => 'Forbidden'], 403),
    ]);

    // Expect a failure naming the refusal
    bmlCommand()
        ->expectsOutputToContain('403')
        ->assertFailed();
});

it('fails naming the missing settings when the connection is not configured', function (): void {
    // Remove the domain
    config()->set('aether-bynder.domain');

    // Expect a failure naming the variable
    bmlCommand()
        ->expectsOutputToContain('BYNDER_DOMAIN')
        ->assertFailed();
});
