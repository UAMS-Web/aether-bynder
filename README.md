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

## Configuration

Every setting is read from an environment variable. The portal address and the credentials have no default: they belong in the host's `.env`, never in a repository. The add-on boots with none of them set.

| Setting | Environment variable | What it holds |
| --- | --- | --- |
| `domain` | `BYNDER_DOMAIN` | The Bynder portal's host name, such as `example.bynder.com`. Required. |
| `client_id` | `BYNDER_CLIENT_ID` | The OAuth 2.0 client id of the portal's app registration. Required unless `BYNDER_PERMANENT_TOKEN` is set. |
| `client_secret` | `BYNDER_CLIENT_SECRET` | The OAuth 2.0 client secret. Required unless `BYNDER_PERMANENT_TOKEN` is set. |
| `permanent_token` | `BYNDER_PERMANENT_TOKEN` | A permanent token, used in place of the client id and secret. Optional. |
| `container` | `BYNDER_CONTAINER` | The handle of the Statamic asset container the add-on uses by default. Optional. |
| `retries` | `BYNDER_RETRIES` | How many times a request is retried after a rate-limit (HTTP 429), a transient server error (HTTP 500, 502, 503 or 504) or a failed connection. Default `3`. |
| `backoff_ms` | `BYNDER_BACKOFF_MS` | The first wait before a retry, in milliseconds; it doubles on each further retry, and a `Retry-After` header from Bynder takes its place. Default `1000`. |

**Waits in a web request are bounded.** In a Control Panel or other web request no single wait before a retry is longer than 30 seconds: a doubling wait is cut to 30 seconds, and a `Retry-After` longer than that ends the request at once with the rate-limit or unavailable error, rather than holding it open past the web server's timeout. A console command or a queued job waits as long as Bynder asks. The 30 seconds are a chosen bound, not a measured Bynder limit.

The connection is configured once `BYNDER_DOMAIN` is set together with either `BYNDER_PERMANENT_TOKEN` or both `BYNDER_CLIENT_ID` and `BYNDER_CLIENT_SECRET`. The **Bynder** utility in the Control Panel (Utilities, then Bynder) reports whether it is, and lists each variable as set or not set without showing any value. Statamic grants the utility through the `access bynder utility` permission.

The utility links to the asset browser's test page (Utilities, then Bynder, then **Open the Bynder asset browser**), where the browser can be tried before a fieldtype embeds it: it searches Bynder by keyword, tag and type, pages through the results, and lists the Bynder ids of the assets chosen. It imports nothing. The page and the search it calls are routes of the utility, so the same permission covers them.

## License

MIT. See [`LICENSE`](LICENSE).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
