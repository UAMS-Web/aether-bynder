<?php

declare(strict_types=1);

use UAMSWeb\Aether\Bynder\Api\Media;
use UAMSWeb\Aether\Bynder\Mapping\BynderMetadata;

require_once __DIR__.'/../Api/helpers.php';

/**
 * A Bynder asset's mappable values are its name, description, copyright,
 * tags and metaproperties, keyed by source, leaving out a source with no
 * value (UAMS-Web/aether-bynder#8).
 *
 * @command  vendor/bin/pest tests/Integration/Mapping/BynderMetadataTest.php
 */
it('keys each value by its source', function (): void {
    // Expect the fixture asset's values
    expect(BynderMetadata::fromMedia(bynderFixtureMedia()))->toBe([
        'name' => ['Campus aerial'],
        'description' => ['The campus from the north.'],
        'copyright' => ['2026 UAMS'],
        'tags' => ['campus', 'aerial'],
        'property:photographer' => ['Jane Example'],
        'property:department' => ['Communications', 'Marketing'],
        'property:limitedrights' => ['Editorial use only'],
    ]);
});

it('leaves out a source with no value', function (): void {
    // An asset with no description, copyright, tags or metaproperties
    $media = new Media(
        id: 'A1',
        name: 'Bare',
        type: 'image',
        description: null,
        thumbnails: [],
        tags: [],
        metaproperties: [],
        copyright: null,
        limited: false,
        limitedDate: null,
        watermarked: false,
        isPublic: false,
        archived: false,
        dateCreated: null,
        dateModified: null,
        width: null,
        height: null,
    );

    // Expect only the name
    expect(BynderMetadata::fromMedia($media))->toBe(['name' => ['Bare']]);
});
