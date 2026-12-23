# Aether Bynder

A Statamic add-on that browses a [Bynder](https://www.bynder.com/) asset library from the Control Panel and brings the chosen assets, their metadata and their credits into Statamic asset containers.

The add-on holds no features yet. The planned work is tracked in [this repository's issues](https://github.com/UAMS-Web/aether-bynder/issues).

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

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
