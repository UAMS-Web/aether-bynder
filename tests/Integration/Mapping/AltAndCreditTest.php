<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Auth\File\User as FileUser;
use Statamic\Events\AssetSaving;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\Store;
use UAMSWeb\Aether\Bynder\Mapping\AltAndCredit;
use UAMSWeb\Aether\Bynder\Mapping\MetadataMapper;

/**
 * Alt text and credit are filled from their configured sources, a value from
 * a fallback or no value at all is flagged for review, and the flag clears
 * when an editor saves the field with their own text
 * (UAMS-Web/aether-bynder#9). Each test has its own container and blueprint
 * directory.
 *
 * @command  vendor/bin/pest tests/Integration/Mapping/AltAndCreditTest.php
 */
beforeEach(function (): void {
    // Give this test its own container store, disk and blueprint directory
    $root = sys_get_temp_dir().'/aether-bynder-alt-'.uniqid('', true);
    File::ensureDirectoryExists($root.'/containers');
    File::ensureDirectoryExists($root.'/disk');
    test()->altRoot = $root;
    $store = Stache::store('asset-containers');
    if ($store instanceof Store) {
        $store->directory($root.'/containers');
    }

    Blueprint::setDirectories(['default' => $root.'/blueprints']);
    config()->set('filesystems.disks.alt-test', ['driver' => 'local', 'root' => $root.'/disk']);

    // Describe the container's alt text, credit and review fields
    $blueprint = Blueprint::make('photos');
    $blueprint->setNamespace('assets');
    $blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'alt', 'field' => ['type' => 'text']],
        ['handle' => 'credit', 'field' => ['type' => 'text']],
        ['handle' => 'needs_review', 'field' => ['type' => 'toggle']],
    ]]]]]]);
    $blueprint->save();

    $container = AssetContainers::make('photos');
    if ($container instanceof AssetContainer) {
        $container->disk('alt-test');
        $container->save();
    }

    // Start from rules that name an explicit source and a fallback for each
    config()->set('aether-bynder.alt', ['field' => 'alt', 'source' => 'property:alt_text', 'fallback' => 'description']);
    config()->set('aether-bynder.credit', ['field' => 'credit', 'source' => 'copyright', 'fallback' => 'property:photographer']);
    config()->set('aether-bynder.review_field');
});

afterEach(function (): void {
    // Remove this test's directories
    $root = test()->altRoot ?? null;
    if (is_string($root)) {
        File::deleteDirectory($root);
    }
});

/**
 * A new, unsaved asset in the test container.
 *
 * @param  string  $path  Its path.
 * @param  array<string, mixed>  $data  Values its fields already hold.
 * @return Asset The asset.
 */
function altAsset(string $path = 'campus.jpg', array $data = []): Asset
{
    $container = AssetContainers::find('photos');
    if (! $container instanceof AssetContainer) {
        throw new RuntimeException('The test container is missing.');
    }

    $asset = $container->makeAsset($path);
    foreach ($data as $key => $value) {
        $asset->set($key, $value);
    }

    return $asset;
}

/**
 * Whether an asset's data holds a key.
 *
 * @param  Asset  $asset  The asset.
 * @param  string  $key  The key.
 * @return bool True when the data holds it, whatever its value.
 */
function altHas(Asset $asset, string $key): bool
{
    $data = $asset->data();

    return $data instanceof Collection && $data->has($key);
}

/**
 * Fill an asset's alt text and credit from Bynder values.
 *
 * @param  Asset  $asset  The asset.
 * @param  array<string, list<string>>  $metadata  The Bynder values, keyed by source.
 */
function altApply(Asset $asset, array $metadata): void
{
    app(AltAndCredit::class)->apply($asset, $metadata);
}

it('takes alt text and credit from their own sources as finished', function (): void {
    // Fill from Bynder values that carry both sources and both fallbacks
    $asset = altAsset();
    altApply($asset, [
        'property:alt_text' => ['A nurse checks a patient chart'],
        'description' => ['Nursing, spring'],
        'copyright' => ['UAMS Communications'],
        'property:photographer' => ['A. Photographer'],
    ]);

    // Expect each from its source, nothing flagged, and the flag key absent
    expect($asset->get('alt'))->toBe('A nurse checks a patient chart')
        ->and($asset->get('credit'))->toBe('UAMS Communications')
        ->and(AltAndCredit::review($asset))->toBe([])
        ->and(altHas($asset, AltAndCredit::REVIEW_KEY))->toBeFalse();
});

it('writes a fallback value and flags it for review', function (): void {
    // Fill from values with only the fallbacks
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring'], 'property:photographer' => ['A. Photographer']]);

    // Expect both written from the fallbacks, and both flagged
    expect($asset->get('alt'))->toBe('Nursing, spring')
        ->and($asset->get('credit'))->toBe('A. Photographer')
        ->and(AltAndCredit::review($asset))->toBe(['alt', 'credit']);
});

it('leaves a field empty and flagged when no configured source has a value', function (): void {
    // Fill from values that name neither source nor fallback
    $asset = altAsset();
    altApply($asset, ['name' => ['campus.jpg'], 'tags' => ['campus']]);

    // Expect both empty and both flagged
    expect($asset->get('alt'))->toBeNull()
        ->and($asset->get('credit'))->toBeNull()
        ->and(AltAndCredit::review($asset))->toBe(['alt', 'credit']);
});

it('flags an empty field when a rule names a source and no fallback', function (): void {
    // Name only a source for the alt text, and give it no value
    config()->set('aether-bynder.alt', ['field' => 'alt', 'source' => 'property:alt_text', 'fallback' => null]);
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring'], 'copyright' => ['UAMS Communications']]);

    // Expect the description not used, the alt text empty and flagged, and the credit finished
    expect($asset->get('alt'))->toBeNull()
        ->and($asset->get('credit'))->toBe('UAMS Communications')
        ->and(AltAndCredit::review($asset))->toBe(['alt']);
});

it('treats a value as a fallback when a rule names a fallback and no source', function (): void {
    // Name only a fallback for the credit
    config()->set('aether-bynder.credit', ['field' => 'credit', 'source' => null, 'fallback' => 'copyright']);
    $asset = altAsset();
    altApply($asset, ['property:alt_text' => ['A nurse'], 'copyright' => ['UAMS Communications']]);

    // Expect the credit written and flagged
    expect($asset->get('credit'))->toBe('UAMS Communications')
        ->and(AltAndCredit::review($asset))->toBe(['credit']);
});

it('leaves a field to the mapping, and never flags it, when its rule is off', function (): void {
    // Turn both rules off
    config()->set('aether-bynder.alt');
    config()->set('aether-bynder.credit');

    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring']]);

    // Expect nothing written, nothing flagged, and no field the rules fill
    expect($asset->get('alt'))->toBeNull()
        ->and(AltAndCredit::review($asset))->toBe([])
        ->and(AltAndCredit::rules())->toBe([])
        ->and(AltAndCredit::fields())->toBe([]);
});

it('names the fields the rules that are on fill', function (): void {
    // Turn the credit rule off and point the alt rule at another field
    config()->set('aether-bynder.alt', ['field' => 'alternative', 'source' => 'description', 'fallback' => null]);
    config()->set('aether-bynder.credit');

    expect(AltAndCredit::fields())->toBe(['alternative']);
});

it('skips a rule whose field the blueprint does not have', function (): void {
    // Point the alt rule at a field the blueprint lacks
    config()->set('aether-bynder.alt', ['field' => 'alternative', 'source' => null, 'fallback' => 'description']);
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring'], 'copyright' => ['UAMS Communications']]);

    // Expect no alt text written or flagged, and the credit rule after it still applied
    expect($asset->get('alternative'))->toBeNull()
        ->and($asset->get('credit'))->toBe('UAMS Communications')
        ->and(AltAndCredit::review($asset))->toBe([]);
});

it('keeps alt text an editor entered, and does not flag it', function (): void {
    // Fill an asset whose alt text an editor wrote
    $asset = altAsset(data: ['alt' => 'Written by an editor']);
    altApply($asset, ['description' => ['Nursing, spring'], 'copyright' => ['UAMS Communications']]);

    // Expect the editor's text kept and only the credit settled
    expect($asset->get('alt'))->toBe('Written by an editor')
        ->and(AltAndCredit::review($asset))->toBe([]);
});

it('clears a fallback flag when a later import finds the finished source', function (): void {
    // Import once with only the fallback, then again with the source
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring'], 'copyright' => ['UAMS Communications']]);
    $flagged = AltAndCredit::review($asset);
    altApply($asset, ['property:alt_text' => ['A nurse checks a patient chart'], 'copyright' => ['UAMS Communications']]);

    // Expect the source to replace the fallback, and the flag to clear
    expect($flagged)->toBe(['alt'])
        ->and($asset->get('alt'))->toBe('A nurse checks a patient chart')
        ->and(AltAndCredit::review($asset))->toBe([]);
});

it('mirrors whether anything needs review to the configured toggle', function (): void {
    // Name the toggle, then fill one asset with a fallback and one from its sources
    config()->set('aether-bynder.review_field', 'needs_review');
    $flagged = altAsset('flagged.jpg');
    altApply($flagged, ['description' => ['Nursing, spring'], 'copyright' => ['UAMS Communications']]);
    $finished = altAsset('finished.jpg');
    altApply($finished, ['property:alt_text' => ['A nurse'], 'copyright' => ['UAMS Communications']]);

    expect($flagged->get('needs_review'))->toBeTrue()
        ->and($finished->get('needs_review'))->toBeFalse();
});

it('leaves a toggle the blueprint does not have unset', function (): void {
    // Name a toggle the blueprint lacks
    config()->set('aether-bynder.review_field', 'missing_toggle');
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring']]);

    expect(altHas($asset, 'missing_toggle'))->toBeFalse()
        ->and(AltAndCredit::review($asset))->toBe(['alt', 'credit']);
});

it('ignores and logs a rule that is not a field with known sources', function (mixed $rule): void {
    // Record what is logged, and configure the unusable alt rule
    Event::fake([MessageLogged::class]);
    config()->set('aether-bynder.alt', $rule);

    // Expect the rule off, and a warning naming the setting
    expect(array_keys(AltAndCredit::rules()))->toBe(['credit']);
    $warnings = collect(Event::dispatched(MessageLogged::class))
        ->map(fn (mixed $call): mixed => is_array($call) ? $call[0] ?? null : null)
        ->filter(fn (mixed $event): bool => $event instanceof MessageLogged && $event->level === 'warning')
        ->values();
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->context)->toBe(['setting' => 'aether-bynder.alt']);
})->with([
    'not an array' => ['description'],
    'no field' => [['source' => 'description']],
    'an empty field' => [['field' => '', 'source' => 'description']],
    'a field that is not text' => [['field' => 3, 'source' => 'description']],
    'an unknown source' => [['field' => 'alt', 'source' => 'caption']],
    'an unknown fallback' => [['field' => 'alt', 'source' => null, 'fallback' => 'property:']],
    'a source that is not text' => [['field' => 'alt', 'source' => ['description']]],
]);

it('clears a flag when an editor saves the field with their own text', function (): void {
    // Import with fallbacks, then have an editor rewrite the alt text and save
    config()->set('aether-bynder.review_field', 'needs_review');
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring'], 'property:photographer' => ['A. Photographer']]);
    $asset->set('alt', 'A nurse checks a patient chart');
    AltAndCredit::whenSaving(new AssetSaving($asset));

    // Expect only the credit still flagged, and the toggle still on
    expect(AltAndCredit::review($asset))->toBe(['credit'])
        ->and($asset->get('needs_review'))->toBeTrue();

    // Rewrite the credit too, and expect nothing flagged and the toggle off
    $asset->set('credit', 'Jane Doe, UAMS');
    AltAndCredit::whenSaving(new AssetSaving($asset));
    expect(AltAndCredit::review($asset))->toBe([])
        ->and(altHas($asset, AltAndCredit::REVIEW_KEY))->toBeFalse()
        ->and($asset->get('needs_review'))->toBeFalse();
});

it('keeps a flag when the asset is saved with the value the add-on wrote, or with none', function (): void {
    // Import with a fallback alt text and no credit, then save without touching either
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring']]);
    AltAndCredit::whenSaving(new AssetSaving($asset));
    $unchanged = AltAndCredit::review($asset);

    // Clear the alt text and save again
    $asset->set('alt', '');
    AltAndCredit::whenSaving(new AssetSaving($asset));

    expect($unchanged)->toBe(['alt', 'credit'])
        ->and(AltAndCredit::review($asset))->toBe(['alt', 'credit']);
});

it('keeps a flag whose rule has since been turned off', function (): void {
    // Flag the alt text, turn its rule off, and save with new text
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring'], 'copyright' => ['UAMS Communications']]);
    config()->set('aether-bynder.alt');
    $asset->set('alt', 'Rewritten');
    AltAndCredit::whenSaving(new AssetSaving($asset));

    expect(AltAndCredit::review($asset))->toBe(['alt']);
});

it('clears the flag through the save listener the add-on registers', function (): void {
    // Import with a fallback, save it, then rewrite the alt text and save again
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring'], 'copyright' => ['UAMS Communications']]);
    $asset->save();
    $saved = AltAndCredit::review($asset);
    $asset->set('alt', 'A nurse checks a patient chart');
    $asset->save();

    expect($saved)->toBe(['alt'])
        ->and(AltAndCredit::review($asset))->toBe([]);
});

it('stores the flag list as a list, whichever kinds it holds', function (): void {
    // Finish the alt text and fall back for the credit
    $asset = altAsset();
    altApply($asset, ['property:alt_text' => ['A nurse'], 'property:photographer' => ['A. Photographer']]);

    expect($asset->get(AltAndCredit::REVIEW_KEY))->toBe(['credit']);
});

it('flags a field that holds no value and that nothing filled', function (mixed $empty): void {
    // Start from an empty alt text, and fill nothing
    $asset = altAsset(data: ['alt' => $empty]);
    altApply($asset, ['copyright' => ['UAMS']]);

    expect(AltAndCredit::review($asset))->toBe(['alt']);
})->with([
    'null' => [null],
    'an empty string' => [''],
    'an empty list' => [[]],
]);

it('neither applies nor logs a rule that is turned off', function (): void {
    // Record what is logged, and turn the alt rule off
    Event::fake([MessageLogged::class]);
    config()->set('aether-bynder.alt');

    expect(array_keys(AltAndCredit::rules()))->toBe(['credit']);
    Event::assertNotDispatched(MessageLogged::class);
});

it('leaves alone a save of something other than an asset', function (): void {
    expect(fn () => AltAndCredit::whenSaving(new AssetSaving('not an asset')))->not->toThrow(Throwable::class);
});

it('reads only the known kinds from the stored flag list', function (): void {
    // Store a list with an unknown kind, a repeat and the kinds out of order
    $asset = altAsset(data: [AltAndCredit::REVIEW_KEY => ['credit', 'other', 'alt', 'credit']]);

    expect(AltAndCredit::review($asset))->toBe(['alt', 'credit'])
        ->and(AltAndCredit::review(altAsset(data: [AltAndCredit::REVIEW_KEY => 'alt'])))->toBe([])
        ->and(AltAndCredit::review(altAsset(data: [AltAndCredit::REVIEW_KEY => [['alt'], 'credit', 3]])))->toBe(['credit']);
});

it('lists the saved assets that need review, by path, with what each needs', function (): void {
    // Put each asset's file on the disk, since the container lists the files it holds
    foreach (['a-both.jpg', 'b-alt.jpg', 'c-finished.jpg'] as $path) {
        File::put(test()->altRoot.'/disk/'.$path, 'image');
    }

    // Save one asset needing alt text, one needing both, and one needing nothing
    $alt = altAsset('b-alt.jpg');
    altApply($alt, ['description' => ['Nursing'], 'copyright' => ['UAMS']]);
    $alt->save();
    $both = altAsset('a-both.jpg');
    altApply($both, []);
    $both->save();
    $finished = altAsset('c-finished.jpg');
    altApply($finished, ['property:alt_text' => ['A nurse'], 'copyright' => ['UAMS']]);
    $finished->save();

    // Expect the two flagged, in path order, with what each needs
    $pending = array_map(fn (array $item): array => [$item['asset']->path(), $item['review']], AltAndCredit::pending());
    expect($pending)->toBe([['a-both.jpg', ['alt', 'credit']], ['b-alt.jpg', ['alt']]]);
});

it('writes values through the mapper, recording them for the next import', function (): void {
    // Fill from the sources
    $asset = altAsset();
    altApply($asset, ['property:alt_text' => ['A nurse'], 'copyright' => ['UAMS']]);

    expect($asset->get(MetadataMapper::MAPPED_KEY))->toBe(['alt' => 'A nurse', 'credit' => 'UAMS']);
});

/**
 * The HTML of the Bynder utility, fetched as a super user.
 *
 * @return string The utility's HTML, as the Control Panel page carries it.
 */
function altUtilityHtml(): string
{
    // Make a super user, one call each, since the fluent setters return mixed
    $user = new FileUser;
    $user->id('alt-admin');
    $user->email('alt-admin@example.test');
    $user->makeSuper();

    // Visit the utility and read the HTML the Inertia page carries
    $url = cp_route('utilities.bynder');
    $page = test()->actingAs($user)->get(is_string($url) ? $url : '')->assertOk()->viewData('page');
    $props = is_array($page) ? ($page['props'] ?? null) : null;

    return is_array($props) && is_string($props['html'] ?? null) ? $props['html'] : '';
}

it('lists the assets needing review in the Bynder utility, linked to each', function (): void {
    // Save an asset whose alt text came from the fallback and whose credit is missing
    File::put(test()->altRoot.'/disk/campus.jpg', 'image');
    $asset = altAsset();
    altApply($asset, ['description' => ['Nursing, spring']]);
    $asset->save();

    // Expect one row, linked to the asset's edit page, naming both values
    $html = altUtilityHtml();
    $editUrl = $asset->editUrl();
    expect(substr_count($html, 'data-review-item'))->toBe(1)
        ->and($html)->toContain('href="'.e(is_string($editUrl) ? $editUrl : '').'"')
        ->and($html)->toContain('>campus.jpg</a>')
        ->and($html)->toContain('Alt text, Credit')
        ->and($html)->not->toContain('data-review-empty');
});

it('says in the Bynder utility when no asset needs review', function (): void {
    // Render the utility with nothing flagged
    $html = altUtilityHtml();

    expect($html)->toContain('data-review-empty')
        ->and($html)->not->toContain('data-review-item');
});
