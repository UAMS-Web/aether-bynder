<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Statamic\Auth\File\User as FileUser;
use Statamic\CP\Utilities\Utility as UtilityItem;
use Statamic\Facades\Utility;
use Statamic\Statamic;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * The add-on boots with no Bynder settings, and its utility reports the
 * connection without rendering a secret.
 *
 * @command  vendor/bin/pest tests/Integration/BynderUtilityTest.php
 */
beforeEach(function (): void {
    // Start every test with no Bynder setting, whatever the environment holds
    foreach (array_keys(Configuration::VARIABLES) as $key) {
        config()->set("aether-bynder.{$key}");
    }
});

/**
 * Fetch the Bynder utility page as a super user.
 *
 * @return array{0: string, 1: string} The utility's HTML, as the Control Panel page carries it, and the whole response body.
 */
function bynderUtilityPage(): array
{
    // Make a super user, one call each, since the fluent setters return mixed
    $user = new FileUser;
    $user->id('bynder-admin');
    $user->email('admin@example.test');
    $user->makeSuper();

    // Visit the utility as that user
    $url = cp_route('utilities.bynder');
    $response = test()->actingAs($user)
        ->get(is_string($url) ? $url : '')
        ->assertOk();

    // Read the HTML the Inertia page carries
    $page = $response->viewData('page');
    $props = is_array($page) ? ($page['props'] ?? null) : null;
    $html = is_array($props) && is_string($props['html'] ?? null) ? $props['html'] : '';

    return [$html, (string) $response->getContent()];
}

it('boots and registers the utility with no Bynder configuration present', function (): void {
    // Find the utility among those Statamic registers
    $utility = Utility::boot()->find('bynder');
    if (! $utility instanceof UtilityItem) {
        throw new RuntimeException('The bynder utility is not registered.');
    }

    // Expect it named and described for the utilities list, and the settings to say not configured
    expect($utility->title())->toBe('Bynder')
        ->and($utility->icon())->toBe(Statamic::svg('icons/assets'))
        ->and($utility->description())->toBe('Whether the Bynder connection is configured, and which of its environment variables are set.')
        ->and(app(Configuration::class)->isConfigured())->toBeFalse();
});

it('reads the settings afresh from config each time they are resolved', function (): void {
    // Resolve once unconfigured, then configure and resolve again
    $before = app(Configuration::class)->isConfigured();
    config()->set('aether-bynder.domain', 'portal.example.test');
    config()->set('aether-bynder.permanent_token', 'token');

    // Expect the second resolve to see the change
    expect($before)->toBeFalse()
        ->and(app(Configuration::class)->isConfigured())->toBeTrue();
});

it('reports a missing configuration as not configured', function (): void {
    // Render the utility with nothing set
    [$html] = bynderUtilityPage();

    // Expect the not-configured status and every variable listed as not set
    $browse = cp_route('utilities.bynder.browse');
    expect($html)->toContain('<a href="'.e(is_string($browse) ? $browse : '').'" data-browse-link>Open the Bynder asset browser</a>')
        ->toContain('data-status="not-configured"')
        ->not->toContain('data-status="configured"')
        ->and(substr_count($html, 'Not set'))->toBe(count(Configuration::VARIABLES));
});

it('reports a configured connection without rendering any value', function (): void {
    // Set every setting to a distinctive value
    $values = [
        'domain' => 'portal-value.example.test',
        'client_id' => 'client-id-value',
        'client_secret' => 'client-secret-value',
        'permanent_token' => 'permanent-token-value',
        'container' => 'container-value',
    ];
    foreach ($values as $key => $value) {
        config()->set("aether-bynder.{$key}", $value);
    }

    // Render the utility and the whole response
    [$html, $body] = bynderUtilityPage();

    // Expect the configured status, and none of the values in the utility itself
    expect($html)->toContain('data-status="configured"')
        ->and(substr_count($html, '>Set<'))->toBe(count($values));
    foreach ($values as $value) {
        expect($html)->not->toContain($value);
    }

    // Expect no credential or portal anywhere in the response. The container's handle reaches the
    // page only as the Browse Bynder action's script variable (#51): it names a Control Panel
    // resource, already in the asset browser's URLs, not a secret.
    foreach (array_diff_key($values, ['container' => true]) as $value) {
        expect($body)->not->toContain($value);
    }
});

it('fails with a clear message, and sends no request, when the connection is used unconfigured', function (): void {
    // Refuse any HTTP request, so a call reaching the HTTP layer would fail differently
    Http::preventStrayRequests();

    // Use the connection as the host would, keeping what it throws
    $thrown = null;
    try {
        app(Configuration::class)->assertConfigured();
    } catch (Throwable $throwable) {
        $thrown = $throwable;
    }

    // Expect the add-on's own exception naming what to set, and no request
    expect($thrown)->toBeInstanceOf(MissingConfiguration::class)
        ->and($thrown?->getMessage())->toStartWith('The Bynder connection is not configured. Set BYNDER_DOMAIN, BYNDER_CLIENT_ID, BYNDER_CLIENT_SECRET in the environment.');
    Http::assertNothingSent();
});
