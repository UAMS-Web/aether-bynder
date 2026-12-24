<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Mapping\MetadataMapper;

/**
 * The mapper writes Bynder values into the fields a mapping names, in each
 * field's shape, skips what it cannot map, keeps a value an editor entered,
 * and leaves an option field empty with a notice when no option matches
 * (UAMS-Web/aether-bynder#8). Each test has its own container and blueprint
 * directory.
 *
 * @command  vendor/bin/pest tests/Integration/Mapping/MetadataMapperTest.php
 */
beforeEach(function (): void {
    // Give this test its own container store, disk and blueprint directory
    $root = sys_get_temp_dir().'/aether-bynder-mapper-'.uniqid('', true);
    File::ensureDirectoryExists($root.'/containers');
    File::ensureDirectoryExists($root.'/disk');
    test()->mapperRoot = $root;
    $store = Stache::store('asset-containers');
    if ($store instanceof Store) {
        $store->directory($root.'/containers');
    }

    Blueprint::setDirectories(['default' => $root.'/blueprints']);
    config()->set('filesystems.disks.mapper-test', ['driver' => 'local', 'root' => $root.'/disk']);

    // Describe the container's fields, one of each shape the mapper writes
    mapBlueprint(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'caption', 'field' => ['type' => 'textarea']],
        ['handle' => 'keywords', 'field' => ['type' => 'taggable']],
        ['handle' => 'credits', 'field' => ['type' => 'list']],
        ['handle' => 'department', 'field' => ['type' => 'select', 'options' => ['communications' => 'Communications', 'marketing' => 'Marketing']]],
        ['handle' => 'departments', 'field' => ['type' => 'checkboxes', 'options' => ['communications', 'marketing']]],
        ['handle' => 'audiences', 'field' => ['type' => 'select', 'multiple' => true, 'options' => [['key' => 'staff', 'value' => 'Staff'], ['key' => 'students', 'value' => 'Students']]]],
        ['handle' => 'unit', 'field' => ['type' => 'radio', 'options' => ['comms' => 'Communications']]],
        ['handle' => 'layout', 'field' => ['type' => 'button_group', 'options' => ['wide', 'narrow']]],
        ['handle' => 'notes', 'field' => ['type' => 'markdown']],
        ['handle' => 'topics', 'field' => ['type' => 'select', 'taggable' => true, 'multiple' => true, 'options' => ['campus' => 'Campus']]],
        ['handle' => 'featured', 'field' => ['type' => 'toggle']],
        ['handle' => 'subjects', 'field' => ['type' => 'terms', 'taxonomies' => ['tags']]],
    ]]]]]]);

    $container = AssetContainers::make('photos');
    if ($container instanceof AssetContainer) {
        $container->disk('mapper-test');
        $container->save();
    }

    // Record what is logged
    Event::fake([MessageLogged::class]);
});

afterEach(function (): void {
    // Remove this test's directories
    $root = test()->mapperRoot ?? null;
    if (is_string($root)) {
        File::deleteDirectory($root);
    }
});

/**
 * Save the test container's asset blueprint.
 *
 * @param  array<string, mixed>  $contents  The blueprint's contents.
 */
function mapBlueprint(array $contents): void
{
    // Set each part on its own, since the fluent setters return mixed
    $blueprint = Blueprint::make('photos');
    $blueprint->setNamespace('assets');
    $blueprint->setContents($contents);
    $blueprint->save();
}

/**
 * The values an asset's fields hold.
 *
 * @param  Asset  $asset  The asset.
 * @return array<array-key, mixed> The values, keyed by field handle.
 */
function mapData(Asset $asset): array
{
    $data = $asset->data();

    return $data instanceof Collection ? $data->all() : [];
}

/**
 * A new, unsaved asset in the test container.
 *
 * @param  array<string, mixed>  $data  Values its fields already hold.
 * @return Asset The asset.
 */
function mapAsset(array $data = []): Asset
{
    $container = AssetContainers::find('photos');
    if (! $container instanceof AssetContainer) {
        throw new RuntimeException('The test container is missing.');
    }

    $asset = $container->makeAsset('campus.jpg');
    foreach ($data as $key => $value) {
        $asset->set($key, $value);
    }

    return $asset;
}

/**
 * The notices logged so far.
 *
 * @return list<MessageLogged> The notices, in order.
 */
function mapNotices(): array
{
    $notices = [];
    foreach (Event::dispatched(MessageLogged::class) as $call) {
        $event = is_array($call) ? $call[0] ?? null : null;
        if ($event instanceof MessageLogged && $event->level === 'notice') {
            $notices[] = $event;
        }
    }

    return $notices;
}

it("writes each mapped value in its field's shape and records what it wrote", function (): void {
    // Map a value onto each kind of field
    $asset = mapAsset();
    $written = new MetadataMapper()->apply($asset, [
        'name' => ['Campus aerial'],
        'description' => ['The campus from the north.'],
        'tags' => ['campus', 'aerial'],
        'property:credits' => ['Jane Example', 'John Example'],
        'property:department' => ['marketing'],
        'property:departments' => ['MARKETING', 'communications', 'marketing'],
        'property:audiences' => ['students', 'Staff'],
        'property:unit' => ['communications'],
        'property:layout' => ['Narrow'],
    ], [
        'title' => 'name',
        'caption' => 'description',
        'keywords' => 'tags',
        'credits' => 'property:credits',
        'department' => 'property:department',
        'departments' => 'property:departments',
        'audiences' => 'property:audiences',
        'unit' => 'property:unit',
        'layout' => 'property:layout',
    ]);

    // Expect text joined, lists kept, and options matched by key or label in any case, once each
    $expected = [
        'title' => 'Campus aerial',
        'caption' => 'The campus from the north.',
        'keywords' => ['campus', 'aerial'],
        'credits' => ['Jane Example', 'John Example'],
        'department' => 'marketing',
        'departments' => ['marketing', 'communications'],
        'audiences' => ['students', 'staff'],
        'unit' => 'comms',
        'layout' => 'narrow',
    ];
    expect($written)->toBe(array_keys($expected))
        ->and(array_intersect_key(mapData($asset), $expected))->toBe($expected)
        ->and($asset->get(MetadataMapper::MAPPED_KEY))->toBe($expected)
        ->and(mapNotices())->toBe([]);
});

it('joins several values for a text field with a comma', function (): void {
    // Map two values onto a text field
    $asset = mapAsset();
    new MetadataMapper()->apply($asset, ['property:photographer' => ['Jane Example', 'John Example']], ['title' => 'property:photographer']);

    // Expect them joined
    expect($asset->get('title'))->toBe('Jane Example, John Example');
});

it('skips a field the blueprint lacks and a source with no value, without error', function (): void {
    // Map onto a missing field, from a missing source, and from an empty one
    $asset = mapAsset();
    $written = new MetadataMapper()->apply($asset, [
        'name' => ['Campus aerial'],
        'copyright' => [],
        'property:unused' => ['Ignored'],
    ], [
        'creator' => 'name',
        'title' => 'description',
        'caption' => 'copyright',
    ]);

    // Expect nothing written or recorded, and the Bynder value no mapping names ignored
    expect($written)->toBe([])
        ->and(mapData($asset))->toBe([])
        ->and(mapNotices())->toBe([]);
});

it('keeps a value an editor entered, and rewrites one it wrote itself', function (): void {
    // An asset whose title was mapped, then edited, and whose caption still holds the mapped value
    $asset = mapAsset([
        'title' => 'Edited title',
        'caption' => 'Old description',
        MetadataMapper::MAPPED_KEY => ['title' => 'Old name', 'caption' => 'Old description', 'keywords' => ['old']],
    ]);

    // Apply the mapping again with new Bynder values
    $written = new MetadataMapper()->apply($asset, [
        'name' => ['New name'],
        'description' => ['New description'],
        'tags' => ['new'],
    ], ['title' => 'name', 'caption' => 'description', 'keywords' => 'tags']);

    // Expect the edited title and the cleared keywords kept, the mapped caption updated, and the record kept for the others
    expect($written)->toBe(['caption'])
        ->and($asset->get('title'))->toBe('Edited title')
        ->and($asset->get('caption'))->toBe('New description')
        ->and($asset->get('keywords'))->toBeNull()
        ->and($asset->get(MetadataMapper::MAPPED_KEY))->toBe(['title' => 'Old name', 'caption' => 'New description', 'keywords' => ['old']]);
});

it('keeps a value entered before any mapping ran', function (mixed $entered): void {
    // An asset with a value and no record of a mapping
    $asset = mapAsset(['title' => $entered]);

    // Apply a mapping onto it
    $written = new MetadataMapper()->apply($asset, ['name' => ['Campus aerial']], ['title' => 'name']);

    // Expect the value kept and nothing recorded
    expect($written)->toBe([])
        ->and($asset->get('title'))->toBe($entered)
        ->and($asset->get(MetadataMapper::MAPPED_KEY))->toBeNull();
})->with([
    'text' => 'Typed by an editor',
    'zero' => '0',
    'a list' => [['x']],
]);

it('fills an empty field it never wrote', function (mixed $empty): void {
    // An asset whose title is empty, with a record naming another field only
    $asset = mapAsset(['title' => $empty, MetadataMapper::MAPPED_KEY => ['caption' => 'Old description']]);

    // Apply a mapping onto it
    new MetadataMapper()->apply($asset, ['name' => ['Campus aerial']], ['title' => 'name']);

    // Expect the title filled
    expect($asset->get('title'))->toBe('Campus aerial');
})->with([
    'null' => null,
    'an empty string' => '',
    'an empty list' => [[]],
]);

it('keeps a field an editor cleared after it was written', function (mixed $empty): void {
    // An asset whose title was written, then cleared
    $asset = mapAsset(['title' => $empty, MetadataMapper::MAPPED_KEY => ['title' => 'Old name']]);

    // Apply the mapping again
    $written = new MetadataMapper()->apply($asset, ['name' => ['Campus aerial']], ['title' => 'name']);

    // Expect the title still cleared
    expect($written)->toBe([])
        ->and($asset->get('title'))->toBe($empty);
})->with([
    'null' => null,
    'an empty string' => '',
    'an empty list' => [[]],
]);

it('goes on to the next field after one it skips', function (string $skipped): void {
    // Map a field that is skipped, then one that is written
    [$metadata, $mapping] = match ($skipped) {
        'missing' => [[], ['creator' => 'name']],
        'filled' => [['description' => ['New']], ['caption' => 'description']],
        default => [['property:department' => ['Finance']], ['department' => 'property:department']],
    };
    $asset = mapAsset(['caption' => 'Typed by an editor']);
    $written = new MetadataMapper()->apply($asset, [...$metadata, 'name' => ['Campus aerial']], [...$mapping, 'title' => 'name']);

    // Expect the later field written
    expect($written)->toBe(['title'])
        ->and($asset->get('title'))->toBe('Campus aerial');
})->with([
    'a field the blueprint lacks' => 'missing',
    'a field an editor filled' => 'filled',
    'an option field with no match' => 'unmatched',
]);

it('treats a field its record names as written, whatever the record holds', function (): void {
    // An empty title whose record entry holds nothing
    $asset = mapAsset(['title' => null, MetadataMapper::MAPPED_KEY => ['title' => null]]);

    // Apply the mapping again
    $written = new MetadataMapper()->apply($asset, ['name' => ['Campus aerial']], ['title' => 'name']);

    // Expect the title kept empty
    expect($written)->toBe([])
        ->and($asset->get('title'))->toBeNull();
});

it('joins the values for a markdown field', function (): void {
    // Map two values onto markdown
    $asset = mapAsset();
    new MetadataMapper()->apply($asset, ['tags' => ['campus', 'aerial']], ['notes' => 'tags']);

    // Expect them joined
    expect($asset->get('notes'))->toBe('campus, aerial');
});

it('leaves a field of a type it cannot shape a value for, with a notice', function (string $handle, string $type): void {
    // Map tags onto the field
    $asset = mapAsset([AssetImporter::ID_KEY => 'A1']);
    $written = new MetadataMapper()->apply($asset, ['tags' => ['campus', 'aerial']], [$handle => 'tags']);

    // Expect the field untouched, nothing recorded, and a notice naming the field and its type
    $notices = mapNotices();
    expect($written)->toBe([])
        ->and($asset->get($handle))->toBeNull()
        ->and($asset->get(MetadataMapper::MAPPED_KEY))->toBeNull()
        ->and($notices)->toHaveCount(1)
        ->and($notices[0]->message)->toBe('An asset field is of a type Bynder values are not mapped onto, so it was left as it is.')
        ->and($notices[0]->context)->toBe(['container' => 'photos', 'bynder_id' => 'A1', 'field' => $handle, 'type' => $type]);
})->with([
    'a toggle' => ['featured', 'toggle'],
    'a taxonomy' => ['subjects', 'terms'],
]);

it('keeps values matching no option for a select that allows custom values', function (): void {
    // Map one known and one new topic onto a taggable select
    $asset = mapAsset();
    new MetadataMapper()->apply($asset, ['tags' => ['CAMPUS', 'aerial']], ['topics' => 'tags']);

    // Expect the known one by its key and the new one as given, with no notice
    expect($asset->get('topics'))->toBe(['campus', 'aerial'])
        ->and(mapNotices())->toBe([]);
});

it('leaves an option field empty and logs a notice when no value matches an option', function (): void {
    // Map a department Bynder has no option for
    $asset = mapAsset([AssetImporter::ID_KEY => 'A1']);
    $written = new MetadataMapper()->apply($asset, ['property:department' => ['Finance', 'Facilities']], ['department' => 'property:department']);

    // Expect the field empty, nothing recorded, and a notice naming the asset, the field and the values
    $notices = mapNotices();
    expect($written)->toBe([])
        ->and($asset->get('department'))->toBeNull()
        ->and($asset->get(MetadataMapper::MAPPED_KEY))->toBeNull()
        ->and($notices)->toHaveCount(1)
        ->and($notices[0]->message)->toBe('Bynder values match no option of an asset field, so they were not mapped.')
        ->and($notices[0]->context)->toBe(['container' => 'photos', 'bynder_id' => 'A1', 'field' => 'department', 'values' => ['Finance', 'Facilities']]);
});

it('maps the values that match an option and logs the rest', function (): void {
    // Map one known and one unknown department onto the checkboxes
    $asset = mapAsset();
    new MetadataMapper()->apply($asset, ['property:departments' => ['Finance', 'communications']], ['departments' => 'property:departments']);

    // Expect the known one mapped and the unknown one in a notice
    $notices = mapNotices();
    expect($asset->get('departments'))->toBe(['communications'])
        ->and($notices)->toHaveCount(1)
        ->and($notices[0]->context['values'] ?? null)->toBe(['Finance']);
});

it('takes the first match for a field that holds one option', function (): void {
    // Map two departments onto a single select
    $asset = mapAsset();
    new MetadataMapper()->apply($asset, ['property:department' => ['Communications', 'marketing']], ['department' => 'property:department']);

    // Expect the first
    expect($asset->get('department'))->toBe('communications');
});

it('records nothing when it writes nothing', function (): void {
    // An asset with a record from an earlier run
    $asset = mapAsset([MetadataMapper::MAPPED_KEY => ['title' => 'Old name']]);

    // Apply a mapping with nothing to write
    new MetadataMapper()->apply($asset, [], ['title' => 'name']);

    // Expect the record unchanged
    expect($asset->get(MetadataMapper::MAPPED_KEY))->toBe(['title' => 'Old name']);
});

it('reads options from each shape Statamic stores', function (mixed $options, string $value, mixed $expected): void {
    // Give the department field the options under test
    mapBlueprint(['fields' => [
        ['handle' => 'department', 'field' => ['type' => 'select', 'options' => $options]],
    ]]);

    // Map a value onto it
    $asset = mapAsset();
    new MetadataMapper()->apply($asset, ['property:department' => [$value]], ['department' => 'property:department']);

    // Expect the option's key, or nothing
    expect($asset->get('department'))->toBe($expected);
})->with([
    'a list, by key' => [['communications', 'marketing'], 'Marketing', 'marketing'],
    'labels by key, by label' => [['comms' => 'Communications'], 'communications', 'comms'],
    'labels by key, by key' => [['comms' => 'Communications'], 'COMMS', 'comms'],
    'key and value pairs, by label' => [[['key' => 'comms', 'value' => 'Communications']], 'Communications', 'comms'],
    'a pair with no value, by key' => [[['key' => 'comms']], 'comms', 'comms'],
    'a number key' => [[10 => 'Ten'], 'ten', '10'],
    'a pair with no key' => [[['value' => 'Communications']], 'Communications', null],
    'a number label' => [['five' => 5], '5', 'five'],
    'a number key with a label that is not text, by key' => [[10 => ['Ten']], '10', '10'],
    'a number key with a label that is not text, no match' => [[10 => ['Ten']], 'nine', null],
    'a list holding a pair and text' => [[['key' => 'comms', 'value' => 'Communications'], 'marketing'], 'marketing', null],
    'a label that is not text' => [['comms' => ['Communications']], 'comms', 'comms'],
    'no options' => [null, 'comms', null],
]);
