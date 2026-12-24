<?php

declare(strict_types=1);

use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * The settings decide whether the connection is configured, name what is
 * missing, and report each variable without its value.
 *
 * @command  vendor/bin/pest tests/Unit/ConfigurationTest.php
 */
it('names the variables the connection still needs', function (array $settings, array $missing): void {
    // Read what is missing from the given settings
    $configuration = new Configuration($settings);

    // Expect exactly the named variables, and configured only when there are none
    expect($configuration->missing())->toBe($missing)
        ->and($configuration->isConfigured())->toBe($missing === []);
})->with([
    'nothing set' => [[], ['BYNDER_DOMAIN', 'BYNDER_CLIENT_ID', 'BYNDER_CLIENT_SECRET']],
    'every value null' => [['domain' => null, 'client_id' => null, 'client_secret' => null, 'permanent_token' => null, 'container' => null], ['BYNDER_DOMAIN', 'BYNDER_CLIENT_ID', 'BYNDER_CLIENT_SECRET']],
    'domain only' => [['domain' => 'portal.test'], ['BYNDER_CLIENT_ID', 'BYNDER_CLIENT_SECRET']],
    'OAuth client without the secret' => [['domain' => 'portal.test', 'client_id' => 'id'], ['BYNDER_CLIENT_SECRET']],
    'OAuth client without the id' => [['domain' => 'portal.test', 'client_secret' => 'secret'], ['BYNDER_CLIENT_ID']],
    'OAuth client complete' => [['domain' => 'portal.test', 'client_id' => 'id', 'client_secret' => 'secret'], []],
    'permanent token in place of the client' => [['domain' => 'portal.test', 'permanent_token' => 'token'], []],
    'permanent token without the domain' => [['permanent_token' => 'token'], ['BYNDER_DOMAIN']],
    'blank values count as unset' => [['domain' => '  ', 'client_id' => '', 'client_secret' => "\t"], ['BYNDER_DOMAIN', 'BYNDER_CLIENT_ID', 'BYNDER_CLIENT_SECRET']],
    'a value that is not a string counts as unset' => [['domain' => 42, 'permanent_token' => true], ['BYNDER_DOMAIN', 'BYNDER_CLIENT_ID', 'BYNDER_CLIENT_SECRET']],
    'the container is not needed' => [['domain' => 'portal.test', 'permanent_token' => 'token', 'container' => null], []],
]);

it('fails with a message naming the missing variables, and the token alternative only when the client is missing', function (array $settings, string $message): void {
    // Ask the configuration to assert itself and keep what it throws
    $thrown = null;
    try {
        new Configuration($settings)->assertConfigured();
    } catch (MissingConfiguration $missingConfiguration) {
        $thrown = $missingConfiguration;
    }

    // Expect the add-on's own exception with exactly this message
    expect($thrown)->toBeInstanceOf(MissingConfiguration::class)
        ->and($thrown?->getMessage())->toBe($message);
})->with([
    'nothing set' => [[], 'The Bynder connection is not configured. Set BYNDER_DOMAIN, BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET in the environment. BYNDER_PERMANENT_TOKEN may be set in place of BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.'],
    'the client secret missing' => [['domain' => 'portal.test', 'client_id' => 'id'], 'The Bynder connection is not configured. Set BYNDER_CLIENT_SECRET in the environment. BYNDER_PERMANENT_TOKEN may be set in place of BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.'],
    'the client id missing' => [['domain' => 'portal.test', 'client_secret' => 'secret'], 'The Bynder connection is not configured. Set BYNDER_CLIENT_ID in the environment. BYNDER_PERMANENT_TOKEN may be set in place of BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.'],
    'only the domain missing' => [['permanent_token' => 'token'], 'The Bynder connection is not configured. Set BYNDER_DOMAIN in the environment.'],
]);

it('does not throw when the connection is configured', function (): void {
    // Assert a complete configuration
    $configuration = new Configuration(['domain' => 'portal.test', 'permanent_token' => 'token']);

    // Expect no exception
    expect(fn () => $configuration->assertConfigured())->not->toThrow(MissingConfiguration::class);
});

it('reports each variable as set or not set and never a value', function (): void {
    // Build settings whose values are distinctive
    $configuration = new Configuration([
        'domain' => 'portal.test',
        'client_id' => 'id-value',
        'client_secret' => 'secret-value',
        'permanent_token' => '',
    ]);

    // Expect one row per variable, in order, carrying only the name and the flag
    expect($configuration->statuses())->toBe([
        ['variable' => 'BYNDER_DOMAIN', 'set' => true],
        ['variable' => 'BYNDER_CLIENT_ID', 'set' => true],
        ['variable' => 'BYNDER_CLIENT_SECRET', 'set' => true],
        ['variable' => 'BYNDER_PERMANENT_TOKEN', 'set' => false],
        ['variable' => 'BYNDER_CONTAINER', 'set' => false],
    ]);
});

it('reads every setting from its environment variable with no default', function (): void {
    // Read the config file's source
    $source = (string) file_get_contents(__DIR__.'/../../config/aether-bynder.php');

    // Collect each `'key' => env('VARIABLE'),` entry: one argument, so no default
    preg_match_all("/^\s*'(\w+)' => env\('(\w+)'\),$/m", $source, $matches);

    // Expect the entries to be exactly the settings and their variables
    expect(array_combine($matches[1], $matches[2]))->toBe(Configuration::VARIABLES)
        ->and(array_keys((array) (require __DIR__.'/../../config/aether-bynder.php')))->toBe(array_keys(Configuration::VARIABLES));
});
