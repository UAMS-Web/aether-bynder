<?php

declare(strict_types=1);

use Statamic\Facades\Addon;
use UAMSWeb\Aether\Bynder\Import\DnsHostResolver;
use UAMSWeb\Aether\Bynder\Import\HostResolver;
use UAMSWeb\Aether\Bynder\ServiceProvider;

/**
 * The add-on boots inside a minimal Statamic.
 *
 * @command  vendor/bin/pest tests/Integration/ServiceProviderTest.php
 */
it('is discovered by Statamic as an add-on', function (): void {
    // Expect the add-on among those Statamic booted
    expect(Addon::all()->map->package()->all())->toContain('uams-web/aether-bynder');
});

it('publishes its config file under the tag the README names', function (): void {
    // Read the paths published under the config tag
    $paths = ServiceProvider::pathsToPublish(null, 'aether-bynder-config');

    // Expect the package config to publish to the app's config directory
    expect(array_map(realpath(...), array_keys($paths)))->toBe([realpath(__DIR__.'/../../config/aether-bynder.php')])
        ->and(array_values($paths))->toBe([config_path('aether-bynder.php')]);
});

it('resolves download hosts through the system resolver', function (): void {
    // Expect the binding the importer checks hosts with
    expect(app(HostResolver::class))->toBeInstanceOf(DnsHostResolver::class);
});
