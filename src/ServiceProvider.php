<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Statamic\Facades\Utility;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\Bynder\Api\Client;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. Register the add-on's tags, fieldtypes, listeners, routes and
 * the like here, using the properties `AddonServiceProvider` documents, or in
 * `bootAddon()` for anything that needs Statamic booted first.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    // A property default holds no executable line, so coverage reports each item as uncovered
    // although tests/Unit/ViteBuildTest.php pins the whole array against vite.config.js.
    // The one marker below removes all four item mutants, for that one reason.
    // check-mutate-ignore-breadth reports a marker that removes more than one, so it is recorded
    // in tests/mutate-ignore-breadth.baseline.json; remove that entry when the marker goes.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * Bind the settings, read afresh from config on each resolve so a changed
     * config is seen, and the API client built on them.
     */
    #[\Override]
    public function register(): void
    {
        // Build the settings from the config each time they are asked for
        $this->app->bind(Configuration::class, Configuration::fromConfig(...));

        // Build the API client on the current settings, the HTTP factory and the default cache store
        $this->app->bind(Client::class, fn (Application $app): Client => new Client(
            $app->make(Configuration::class),
            $app->make(HttpFactory::class),
            $app->make(CacheFactory::class)->store(),
        ));
    }

    /**
     * Boot the add-on once Statamic has booted: register the Bynder utility,
     * which reports whether the connection is configured.
     */
    public function bootAddon(): void
    {
        // Register the utility when Statamic boots its utilities
        Utility::extend(function (): void {
            // Describe and render the utility, one call each, since the fluent setters return mixed.
            // Statamic titles it `Bynder` from its handle, so no title is set.
            $utility = Utility::register('bynder');
            $utility->icon('assets');
            $utility->description(__('Whether the Bynder connection is configured, and which of its environment variables are set.'));
            $utility->view('aether-bynder::utility', function (): array {
                // Pass names and set flags only, never a value
                $configuration = $this->app->make(Configuration::class);

                return [
                    'configured' => $configuration->isConfigured(),
                    'settings' => $configuration->statuses(),
                ];
            });
        });
    }
}
