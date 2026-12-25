<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Statamic\Events\AssetSaving;
use Statamic\Facades\Utility;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\WaitLimit;
use UAMSWeb\Aether\Bynder\Console\ListMetaproperties;
use UAMSWeb\Aether\Bynder\Http\Controllers\BrowserController;
use UAMSWeb\Aether\Bynder\Http\Controllers\ImportController;
use UAMSWeb\Aether\Bynder\Http\Controllers\SignInController;
use UAMSWeb\Aether\Bynder\Import\BynderSource;
use UAMSWeb\Aether\Bynder\Import\DnsHostResolver;
use UAMSWeb\Aether\Bynder\Import\HostResolver;
use UAMSWeb\Aether\Bynder\Import\ImportSource;
use UAMSWeb\Aether\Bynder\Mapping\AltAndCredit;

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
     * config is seen, and the longest wait before a retry, which depends on
     * whether the process is a web request, and the resolver an import checks
     * a download's host with. The container builds `Api\Client`
     * on them unaided.
     */
    #[\Override]
    public function register(): void
    {
        // Build the settings from the config each time they are asked for
        $this->app->bind(Configuration::class, Configuration::fromConfig(...));

        // Describe the file an import copies through the interface, so another source can stand in
        $this->app->bind(ImportSource::class, BynderSource::class);

        // Look up where a download would connect through the system resolver, so a test can stand in for it
        $this->app->bind(HostResolver::class, DnsHostResolver::class);

        // Limit each wait in a web request; a console or queued run waits as long as Bynder asks
        $this->app->bind(WaitLimit::class, fn (): WaitLimit => WaitLimit::forProcess($this->app->runningInConsole()));
    }

    /**
     * Boot the add-on once Statamic has booted: register the console command
     * that lists the portal's metaproperties, and the Bynder utility,
     * which reports whether the connection is configured and, for an
     * authorization-code portal, whether someone has signed in, with the asset
     * browser's test page and search and the sign-in as its routes.
     */
    public function bootAddon(): void
    {
        // List the portal's metaproperties, to help write a mapping
        $this->commands([ListMetaproperties::class]);

        // Clear an alt text or credit review flag once an editor replaces the value it was raised for
        Event::listen(AssetSaving::class, AltAndCredit::whenSaving(...));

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

                // For an authorization-code portal, whether someone has signed in, and where Bynder returns
                $signIn = $configuration->usesAuthorizationCode() ? [
                    'signedIn' => $this->app->make(Client::class)->signedIn(),
                    'url' => cp_route('utilities.bynder.sign-in'),
                    'redirectUri' => SignInController::redirectUri(),
                ] : null;

                return [
                    'configured' => $configuration->isConfigured(),
                    'settings' => $configuration->statuses(),
                    'browseUrl' => cp_route('utilities.bynder.browse'),
                    'signIn' => $signIn,
                    'signInResult' => session(SignInController::RESULT_KEY),
                    'review' => array_map(static fn (array $item): array => [
                        'path' => $item['asset']->path(),
                        'container' => $item['asset']->container()->title(),
                        'url' => $item['asset']->editUrl(),
                        'review' => $item['review'],
                    ], AltAndCredit::pending()),
                ];
            });

            // Serve the asset browser's test page and search, and the sign-in, under the utility, behind its permission
            $utility->routes(function (Router $router): void {
                $router->get('browse', [BrowserController::class, 'show'])->name('browse');
                $router->get('media', [BrowserController::class, 'media'])->name('media');
                $router->get('sign-in', [SignInController::class, 'start'])->name('sign-in');
                $router->get('callback', [SignInController::class, 'callback'])->name('callback');
                $router->post('imports', [ImportController::class, 'store'])->name('imports.store');
                $router->get('imports/{import}', [ImportController::class, 'show'])->name('imports.show');
            });
        });
    }
}
