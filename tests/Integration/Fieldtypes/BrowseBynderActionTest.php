<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Statamic\Auth\File\User as FileUser;
use Statamic\Statamic;
use UAMSWeb\Aether\Bynder\Fieldtypes\BrowseBynderAction;
use UAMSWeb\Aether\Bynder\Http\Controllers\BrowserController;

/**
 * The settings the Browse Bynder action of the standard assets field reads
 * (UAMS-Web/aether-bynder#51), provided to the Control Panel's script.
 *
 * @command  vendor/bin/pest tests/Integration/Fieldtypes/BrowseBynderActionTest.php
 */
beforeEach(function (): void {
    // Import into the `bynder` container
    config()->set('aether-bynder.container', 'bynder');
});

/**
 * A Control Panel user, super or without any permission.
 *
 * @param  bool  $super  Whether the user is a super user.
 * @return FileUser The user.
 */
function bbaUser(bool $super): FileUser
{
    // Build the user one call at a time, since the fluent setters return mixed
    $user = new FileUser;
    $user->id($super ? 'bynder-admin' : 'bynder-editor');
    $user->email($super ? 'admin@example.test' : 'editor@example.test');
    if ($super) {
        $user->makeSuper();
    }

    return $user;
}

it('gives a user who may use the utility the import container and the routes', function (): void {
    $this->actingAs(bbaUser(true));

    expect(BrowseBynderAction::settings())->toBe([
        'container' => 'bynder',
        'searchUrl' => cp_route('utilities.bynder.media'),
        'importUrl' => cp_route('utilities.bynder.imports.store'),
        'types' => BrowserController::TYPES,
        'pollInterval' => 1000,
    ]);
});

it('gives nothing to a user without the utility permission', function (): void {
    $this->actingAs(bbaUser(false));

    expect(BrowseBynderAction::settings())->toBeNull();
});

it('gives nothing when no one is signed in', function (): void {
    expect(BrowseBynderAction::settings())->toBeNull();
});

it('gives nothing when no import container is set', function (string $container): void {
    config()->set('aether-bynder.container', $container);
    $this->actingAs(bbaUser(true));

    expect(BrowseBynderAction::settings())->toBeNull();
})->with(['empty' => [''], 'blank' => ['  ']]);

it('provides the settings to the Control Panel script for each request', function (): void {
    $this->actingAs(bbaUser(true));

    $variables = Statamic::jsonVariables(Request::create('/cp'));

    expect($variables)->toHaveKey('aetherBynder')
        ->and($variables['aetherBynder'])->toBe(BrowseBynderAction::settings());
});
