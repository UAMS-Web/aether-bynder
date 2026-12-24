<?php

declare(strict_types=1);

use UAMSWeb\Aether\Bynder\Mapping\FieldMapping;

/**
 * A container's mapping is the default one with the container's own laid over
 * it, dropping a field mapped to null and any entry that is not a field handle
 * mapped to a source (UAMS-Web/aether-bynder#8).
 *
 * @command  vendor/bin/pest tests/Integration/Mapping/FieldMappingTest.php
 */
it('gives the default mapping to a container with none of its own', function (): void {
    // Set a default mapping only
    config()->set('aether-bynder.mapping', ['title' => 'name', 'caption' => 'description']);
    config()->set('aether-bynder.container_mappings', ['other' => ['title' => 'tags']]);

    // Expect the default
    expect(FieldMapping::forContainer('photos'))->toBe(['title' => 'name', 'caption' => 'description']);
});

it("lays a container's own mapping over the default, and drops a field it maps to null", function (): void {
    // Override one default, drop another and add a field
    config()->set('aether-bynder.mapping', ['title' => 'name', 'caption' => 'description']);
    config()->set('aether-bynder.container_mappings', ['photos' => [
        'caption' => 'property:caption',
        'title' => null,
        'creator' => 'property:photographer',
    ]]);

    // Expect the merged mapping, in the default's order first
    expect(FieldMapping::forContainer('photos'))->toBe(['caption' => 'property:caption', 'creator' => 'property:photographer']);
});

it('ignores an entry that is not a field handle mapped to a source', function (): void {
    // Set entries of every unusable kind, and one source with spaces
    config()->set('aether-bynder.mapping', [
        'title' => ' name ',
        0 => 'description',
        'caption' => '',
        'blank' => '   ',
        'number' => 5,
        'list' => ['tags'],
    ]);
    config()->set('aether-bynder.container_mappings', ['photos' => ['creator' => ['x'], 'alt' => null]]);

    // Expect only the usable entry, trimmed
    expect(FieldMapping::forContainer('photos'))->toBe(['title' => 'name']);
});

it('reads no mapping from a setting that is not a list', function (mixed $mapping, mixed $containers): void {
    // Set the settings under test
    config()->set('aether-bynder.mapping', $mapping);
    config()->set('aether-bynder.container_mappings', $containers);

    // Expect no mapping
    expect(FieldMapping::forContainer('photos'))->toBe([]);
})->with([
    'both unset' => [null, null],
    'text' => ['title', 'photos'],
    'a container that is not a list' => [[], ['photos' => 'title']],
]);

it('maps the title and the caption by default', function (): void {
    // Read the shipped config file
    $config = require __DIR__.'/../../../config/aether-bynder.php';
    config()->set('aether-bynder', $config);

    // Expect the shipped defaults
    expect(FieldMapping::forContainer('photos'))->toBe(['title' => 'name', 'caption' => 'description'])
        ->and(config('aether-bynder.container_mappings'))->toBe([]);
});
