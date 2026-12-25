<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Fieldtypes;

use Illuminate\Support\Facades\Gate;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\User;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\Http\Controllers\BrowserController;

/**
 * What the Browse Bynder action of Statamic's standard assets field needs
 * (UAMS-Web/aether-bynder#51). The action is registered in `resources/js/cp.js`
 * and reads these settings as the `aetherBynder` script variable; it shows
 * only on an assets field whose container is the one named here.
 */
final class BrowseBynderAction
{
    /**
     * The name of the Control Panel script variable that carries the settings.
     *
     * @var string
     */
    public const string VARIABLE = 'aetherBynder';

    /**
     * The import container and the routes the action uses, for the current
     * user. Null when no one is signed in, the user lacks the
     * `access bynder utility` permission the routes require, or no import
     * container is set; the action then shows nowhere.
     *
     * @return array{container: string, searchUrl: string, importUrl: string, types: list<string>, pollInterval: int}|null The settings, or null.
     */
    public static function settings(): ?array
    {
        // Offer the action only to someone the utility's routes would serve
        $user = User::current();
        if (! $user instanceof UserContract || Gate::forUser($user)->denies('access bynder utility')) {
            return null;
        }

        // Offer it only where imports have a container to go into
        $container = app(Configuration::class)->value('container');
        if ($container === null) {
            return null;
        }

        return [
            'container' => $container,
            'searchUrl' => self::route('utilities.bynder.media'),
            'importUrl' => self::route('utilities.bynder.imports.store'),
            'types' => BrowserController::TYPES,
            'pollInterval' => 1000,
        ];
    }

    /**
     * A Control Panel route's URL.
     *
     * @param  string  $name  The route's name.
     * @return string The URL.
     */
    private static function route(string $name): string
    {
        /** @var string $url `cp_route` returns the URL Laravel's `route` builds. */
        $url = cp_route($name);

        return $url;
    }
}
