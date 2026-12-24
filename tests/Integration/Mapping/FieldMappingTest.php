<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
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

it('ignores an entry that is not a field handle mapped to a known source, with a warning', function (): void {
    // Set entries of every unusable kind, and two usable sources with spaces
    Event::fake([MessageLogged::class]);
    config()->set('aether-bynder.mapping', [
        'title' => ' name ',
        'credit' => 'property:photographer ',
        0 => 'description',
        'caption' => '',
        'number' => 5,
        'typo' => 'properties:photographer',
        'bare' => 'property:',
        'unknown' => 'author',
    ]);
    config()->set('aether-bynder.container_mappings', ['photos' => ['creator' => ['x'], 'alt' => null]]);

    // Expect the usable entries, trimmed
    expect(FieldMapping::forContainer('photos'))->toBe(['title' => 'name', 'credit' => 'property:photographer']);

    // Expect a warning naming the setting, the field and the source, for each unusable entry
    $warnings = [];
    foreach (Event::dispatched(MessageLogged::class) as $call) {
        $event = is_array($call) ? $call[0] ?? null : null;
        if ($event instanceof MessageLogged && $event->level === 'warning') {
            expect($event->message)->toBe('A Bynder mapping entry is not a field handle mapped to a known source, so it was ignored.');
            $warnings[] = $event->context;
        }
    }

    expect($warnings)->toBe([
        ['setting' => 'aether-bynder.mapping', 'field' => 0, 'source' => 'description'],
        ['setting' => 'aether-bynder.mapping', 'field' => 'caption', 'source' => ''],
        ['setting' => 'aether-bynder.mapping', 'field' => 'number', 'source' => 'int'],
        ['setting' => 'aether-bynder.mapping', 'field' => 'typo', 'source' => 'properties:photographer'],
        ['setting' => 'aether-bynder.mapping', 'field' => 'bare', 'source' => 'property:'],
        ['setting' => 'aether-bynder.mapping', 'field' => 'unknown', 'source' => 'author'],
        ['setting' => 'aether-bynder.container_mappings.photos', 'field' => 'creator', 'source' => 'array'],
    ]);
});

it('takes each source an asset gives', function (string $source): void {
    // Map a field from the source
    config()->set('aether-bynder.mapping', ['title' => $source]);
    config()->set('aether-bynder.container_mappings', []);

    // Expect it kept
    expect(FieldMapping::forContainer('photos'))->toBe(['title' => $source]);
})->with(['name', 'description', 'copyright', 'tags', 'property:x']);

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
