# Aether Bynder

A Statamic add-on that browses a [Bynder](https://www.bynder.com/) asset library from the Control Panel and brings the chosen assets, their metadata and their credits into Statamic asset containers.

It adds a **Bynder Asset** fieldtype whose **Browse Bynder** button searches the portal and imports the chosen assets into an asset container through the queue, fills their fields, alt text and credit from Bynder's metadata, and keeps them current by a scheduled sync and a webhook. Each imported file is copied into the container and served by the site; referencing files on Bynder's delivery network is not supported (see [Copying or referencing assets](https://github.com/UAMS-Web/aether-bynder/wiki/Copying-or-referencing-assets)). The [wiki](https://github.com/UAMS-Web/aether-bynder/wiki) holds the documentation.

## Requirements

- PHP 8.4 or later
- Statamic 6.43.2 or later

## Installation

```bash
composer require uams-web/aether-bynder
```

Statamic discovers the service provider through `extra.laravel.providers` in `composer.json`, so there is nothing to register by hand. To change the add-on's settings, publish its configuration to the host's `config/` directory:

```bash
php artisan vendor:publish --tag=aether-bynder-config
```

## Quick start

Set the portal and the credentials in the host's `.env`, with placeholders replaced by the portal's own values; the add-on boots with none of them set:

```dotenv
BYNDER_DOMAIN=example.bynder.com
BYNDER_CLIENT_ID=your-client-id
BYNDER_CLIENT_SECRET=your-client-secret
BYNDER_CONTAINER=assets
```

Then open **Utilities**, then **Bynder**, in the Control Panel to check the connection, and add a **Bynder Asset** field to a blueprint. The [Walkthrough](https://github.com/UAMS-Web/aether-bynder/wiki/Walkthrough) goes from a blank site to a first import.

## Documentation

- [Walkthrough](https://github.com/UAMS-Web/aether-bynder/wiki/Walkthrough): from a blank site to an entry showing an image imported from Bynder.
- [Setting up the Bynder portal](https://github.com/UAMS-Web/aether-bynder/wiki/Setting-up-the-Bynder-portal): the credentials, their scopes, the authorization-code sign-in and the webhook.
- [Reference](https://github.com/UAMS-Web/aether-bynder/wiki/Reference): every setting and environment variable, metadata mapping, alt text and credit, the sync and webhook, permissions and commands.
- [Troubleshooting](https://github.com/UAMS-Web/aether-bynder/wiki/Troubleshooting): each message the add-on shows or logs, its cause and its fix.
- [Copying or referencing assets](https://github.com/UAMS-Web/aether-bynder/wiki/Copying-or-referencing-assets): why the add-on copies each file rather than linking to Bynder, compared on performance, availability, image manipulation, licensing and withdrawal.

## License

MIT. See [`LICENSE`](LICENSE).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
