<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Stache;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Stache\Stores\Store;
use Statamic\View\Antlers\Language\Runtime\RuntimeParser;
use UAMSWeb\Aether\Bynder\Fieldtypes\BynderAsset;
use UAMSWeb\Aether\Bynder\Http\Controllers\BrowserController;

/**
 * The Bynder asset fieldtype stores Statamic asset ids, one for a field
 * whose `max_files` is 1 and a list otherwise, and gives a template the
 * assets (UAMS-Web/aether-bynder#10). Each test has its own container.
 *
 * @command  vendor/bin/pest tests/Integration/Fieldtypes/BynderAssetTest.php
 */
beforeEach(function (): void {
    // Give this test its own container store and disk, with two images and a PDF
    $root = sys_get_temp_dir().'/aether-bynder-field-'.uniqid('', true);
    File::ensureDirectoryExists($root.'/containers');
    File::ensureDirectoryExists($root.'/disk');
    test()->fieldRoot = $root;
    $store = Stache::store('asset-containers');
    if ($store instanceof Store) {
        $store->directory($root.'/containers');
    }

    config()->set('filesystems.disks.field-test', ['driver' => 'local', 'root' => $root.'/disk', 'url' => '/field-test']);
    foreach (['one.jpg', 'two.jpg', 'report.pdf'] as $file) {
        File::put($root.'/disk/'.$file, 'file');
    }

    $container = AssetContainers::make('bynder');
    if ($container instanceof AssetContainer) {
        $container->disk('field-test');
        $container->save();
    }
});

afterEach(function (): void {
    // Remove this test's directories
    $root = test()->fieldRoot ?? null;
    if (is_string($root)) {
        File::deleteDirectory($root);
    }
});

/**
 * A Bynder asset field with a stored value.
 *
 * @param  array<mixed>  $config  The field's settings, keyed by name.
 * @param  mixed  $value  The stored value.
 * @return BynderAsset The field's fieldtype.
 */
function bynderField(array $config = [], mixed $value = null): BynderAsset
{
    $field = new Field('photo', ['type' => 'bynder_asset', ...$config]);
    $field->setValue($value);

    $fieldtype = $field->fieldtype();
    if (! $fieldtype instanceof BynderAsset) {
        throw new RuntimeException('The bynder_asset fieldtype is not registered.');
    }

    return $fieldtype;
}

/**
 * The fieldtype's `max_files` setting.
 *
 * @return Field The setting's field.
 */
function bynderMaxFiles(): Field
{
    $field = bynderField()->configFields()->get('max_files');
    if (! $field instanceof Field) {
        throw new RuntimeException('The fieldtype has no max_files setting.');
    }

    return $field;
}

it('registers the fieldtype under its handle', function (): void {
    // Find it among the fieldtypes Statamic knows
    $fieldtype = app('statamic.fieldtypes')->get('bynder_asset');

    expect($fieldtype)->toBe(BynderAsset::class)
        ->and(BynderAsset::title())->toBe('Bynder Asset')
        ->and(bynderField()->icon())->toBe('assets')
        ->and(bynderField()->categories())->toBe(['media', 'relationship'])
        ->and(bynderMaxFiles()->config())->toBe([
            'display' => 'Max Files',
            'instructions' => 'The most assets the field holds. Set 1 for a field that holds one asset; leave empty for no limit.',
            'type' => 'integer',
            'min' => 1,
        ]);
});

it('preloads no assets for a fieldtype with no field', function (): void {
    expect(new BynderAsset()->preload()['assets'])->toBe([]);
});

it('stores one id, or null, for a field that holds one asset', function (mixed $submitted, ?string $stored): void {
    expect(bynderField(['max_files' => 1])->process($submitted))->toBe($stored);
})->with([
    'a list' => [['bynder::one.jpg', 'bynder::two.jpg'], 'bynder::one.jpg'],
    'one id' => ['bynder::one.jpg', 'bynder::one.jpg'],
    'an empty list' => [[], null],
    'nothing' => [null, null],
]);

it('stores a list of at most max_files ids, without blanks or repeats', function (array $config, mixed $submitted, array $stored): void {
    expect(bynderField($config)->process($submitted))->toBe($stored);
})->with([
    'no limit' => [[], ['bynder::one.jpg', '', 'bynder::two.jpg', 'bynder::one.jpg', 3], ['bynder::one.jpg', 'bynder::two.jpg']],
    'a limit of two' => [['max_files' => 2], ['bynder::one.jpg', 'bynder::two.jpg', 'bynder::report.pdf'], ['bynder::one.jpg', 'bynder::two.jpg']],
    'a limit given as text' => [['max_files' => '2'], ['bynder::one.jpg', 'bynder::two.jpg', 'bynder::report.pdf'], ['bynder::one.jpg', 'bynder::two.jpg']],
    'a limit of zero, read as none' => [['max_files' => 0], ['bynder::one.jpg', 'bynder::two.jpg'], ['bynder::one.jpg', 'bynder::two.jpg']],
    'one id' => [[], 'bynder::one.jpg', ['bynder::one.jpg']],
    'nothing' => [[], null, []],
]);

it('gives the component the stored ids as a list', function (mixed $stored, array $ids): void {
    expect(bynderField()->preProcess($stored))->toBe($ids);
})->with([
    'one id' => ['bynder::one.jpg', ['bynder::one.jpg']],
    'a list' => [['bynder::one.jpg', 'bynder::two.jpg'], ['bynder::one.jpg', 'bynder::two.jpg']],
    'nothing' => [null, []],
]);

it('preloads a preview of each asset it holds, and the routes the component calls', function (): void {
    // Hold an image, a PDF and an asset that no longer exists
    $meta = bynderField(value: ['bynder::one.jpg', 'bynder::report.pdf', 'bynder::gone.jpg'])->preload();

    expect($meta['assets'])->toHaveCount(2)
        ->and($meta['assets'][0])->toMatchArray(['id' => 'bynder::one.jpg', 'basename' => 'one.jpg', 'isImage' => true])
        ->and($meta['assets'][0]['thumbnail'])->toContain(base64_encode('bynder::one.jpg'))
        ->and($meta['assets'][1])->toBe(['id' => 'bynder::report.pdf', 'basename' => 'report.pdf', 'isImage' => false, 'thumbnail' => null])
        ->and($meta['searchUrl'])->toBe(cp_route('utilities.bynder.media'))
        ->and($meta['importUrl'])->toBe(cp_route('utilities.bynder.imports.store'))
        ->and($meta['types'])->toBe(BrowserController::TYPES)
        ->and($meta['pollInterval'])->toBe(1000);
});

it('gives a template the asset for a field that holds one, or null', function (): void {
    $single = bynderField(['max_files' => 1]);
    $asset = $single->augment('bynder::one.jpg');

    expect($asset)->toBeInstanceOf(Asset::class)
        ->and($asset instanceof Asset ? $asset->id() : null)->toBe('bynder::one.jpg')
        ->and($single->augment('bynder::gone.jpg'))->toBeNull()
        ->and($single->augment(null))->toBeNull();
});

it('gives a template the assets that still exist, in order', function (): void {
    $assets = bynderField()->augment(['bynder::two.jpg', 'bynder::gone.jpg', 'bynder::one.jpg']);

    expect(array_map(fn (Asset $asset): mixed => $asset->id(), is_array($assets) ? $assets : []))->toBe(['bynder::two.jpg', 'bynder::one.jpg']);
});

it('renders its assets in an Antlers template like any asset field', function (): void {
    // Augment a single field and a list field, as an entry's values would be
    $single = new Value('bynder::one.jpg', 'photo', bynderField(['max_files' => 1]));
    $list = new Value(['bynder::one.jpg', 'bynder::report.pdf'], 'gallery', bynderField());

    $parser = app(RuntimeParser::class);
    $html = (string) $parser->parse('{{ photo }}<img src="{{ url }}">{{ /photo }}|{{ gallery }}[{{ basename }}]{{ /gallery }}', ['photo' => $single, 'gallery' => $list]);

    expect($html)->toBe('<img src="/field-test/one.jpg">|[one.jpg][report.pdf]');
});

it('reads max_files as the most assets it holds', function (): void {
    expect(bynderField()->single())->toBeFalse()
        ->and(bynderField(['max_files' => 1])->single())->toBeTrue()
        ->and(bynderField(['max_files' => 3])->max())->toBe(3)
        ->and(bynderField(['max_files' => 'many'])->max())->toBeNull();
});
