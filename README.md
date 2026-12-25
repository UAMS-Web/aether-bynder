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
| `container` | `BYNDER_CONTAINER` | The handle of the Statamic asset container the add-on uses by default, and imports into. Optional, but an import needs it. |
| `folder` | `BYNDER_FOLDER` | The folder in that container an imported asset is saved in, such as `bynder`. Optional: without it, assets are saved at the container's root. |
| `derivative` | `BYNDER_DERIVATIVE` | The Bynder derivative to import in place of the original file, named as Bynder names its thumbnails, such as `webimage`. Optional: without it, the original file is imported. |
| `grant` | `BYNDER_GRANT` | How the client id and secret sign in when no permanent token is set: `client_credentials`, or `authorization_code` for a portal that allows only that grant (see *Signing in with an authorization code* below). Default `client_credentials`. |
| `retries` | `BYNDER_RETRIES` | How many times a request is retried after a rate-limit (HTTP 429), a transient server error (HTTP 500, 502, 503 or 504) or a failed connection. Default `3`. |
| `backoff_ms` | `BYNDER_BACKOFF_MS` | The first wait before a retry, in milliseconds; it doubles on each further retry, and a `Retry-After` header from Bynder takes its place. Default `1000`. |

**Waits in a web request are bounded.** In a Control Panel or other web request no single wait before a retry is longer than 30 seconds: a doubling wait is cut to 30 seconds, and a `Retry-After` longer than that ends the request at once with the rate-limit or unavailable error, rather than holding it open past the web server's timeout. A console command or a queued job waits as long as Bynder asks. The 30 seconds are a chosen bound, not a measured Bynder limit.

The connection is configured once `BYNDER_DOMAIN` is set together with either `BYNDER_PERMANENT_TOKEN` or both `BYNDER_CLIENT_ID` and `BYNDER_CLIENT_SECRET`. The **Bynder** utility in the Control Panel (Utilities, then Bynder) reports whether it is, and lists each variable as set or not set without showing any value. Statamic grants the utility through the `access bynder utility` permission.

### Signing in with an authorization code

A portal whose app allows neither a permanent token nor the client-credentials grant needs a person to sign in to Bynder in the browser. Set `BYNDER_GRANT=authorization_code` with `BYNDER_CLIENT_ID` and `BYNDER_CLIENT_SECRET`, then:

1. In the portal's app registration, add the redirect URI the **Bynder** utility shows: the Control Panel's `utilities/bynder/callback` route, such as `https://example.edu/cp/utilities/bynder/callback`. Give the app the `offline`, `asset:read` and `meta.assetbank:read` scopes the sign-in asks for.
2. In the utility, choose **Sign in to Bynder**, and sign in on the portal's page. Bynder returns to the utility, which reports the sign-in.

The return carries a `state` value the sign-in started with, kept in the person's session and used once; a return without it stores nothing. The add-on keeps Bynder's refresh token encrypted with the application key in the cache store, per portal and client, and uses it for access tokens, keeping a new refresh token whenever Bynder sends one. Requests that need a new access token at the same time take turns under a lock in the same cache store, so one refreshes and the others use its access token; a request gives up after waiting 10 seconds. The `apc`, `session` and `storage` cache stores offer no locks, and with them requests refresh without taking turns. Clearing the cache or changing the application key loses the sign-in, and a refresh token Bynder refuses is dropped; either way the utility asks for a new sign-in. No code or token appears in a log, an error message or the utility. A permanent token, when set, is used instead.

### Importing an asset

An import copies a Bynder asset's file into the `BYNDER_CONTAINER` container, so the site serves its own copy. It downloads the original file (or the `BYNDER_DERIVATIVE` derivative) and saves it through Statamic's asset API, so the asset's metadata is written and Statamic's upload events fire. The asset records the Bynder id as `bynder_id` in its data.

- **Importing the same Bynder asset again returns the asset already imported**, found by its `bynder_id`, rather than copying it a second time, and two imports of one id never run at once.
- **The filename comes from the asset's name**, lowercased with anything but letters, digits and hyphens replaced (`Campus Aerial (final)` becomes `campus-aerial-final.jpg`), or from its Bynder id when the name gives nothing usable. When a file already holds the name, `-2`, `-3` and so on are added.
- **A failed download saves nothing**: the file is downloaded to a temporary file first, which is removed whatever happens. A download may take five minutes.
- **Only a type Statamic allows to be uploaded is saved**: the same list a Control Panel upload is checked against, with `statamic.assets.additional_uploadable_extensions`. The container's source preset applies as it does to an upload.

Imports run on the queue, so a large file does not hold up the request. Two routes of the Bynder utility start one and report it, behind the utility's permission; starting one also needs permission to upload to the container:

- `POST` to `cp/utilities/bynder/imports` with the Bynder id as `id` answers HTTP 202 with the import's `id` and its `status` URL.
- `GET` on that URL answers the import's `state` (`queued`, `running`, `imported` or `failed`), with the asset's `assetId`, `path`, `url` and whether it was `created`, or a `message` when it failed. A status is kept for a day.

The import takes the file's description through the `UAMSWeb\Aether\Bynder\Import\ImportSource` interface, so another source can be bound in its place.

### Mapping Bynder metadata onto asset fields

An import fills the fields of the container's asset blueprint from Bynder's metadata, as two settings in `config/aether-bynder.php` name them (publish the file to change them). Each maps a field handle to a source: `name`, `description`, `copyright`, `tags`, or `property:<name>` for a metaproperty.

- `mapping` is the default for every container: `title` from `name` and `caption` from `description`.
- `container_mappings` holds a container's own mapping, keyed by its handle and laid over the default field by field. A field mapped to `null` drops a default:

  ```php
  'container_mappings' => [
      'images' => ['creator' => 'property:photographer', 'title' => null],
  ],
  ```

`php artisan aether-bynder:metaproperties` lists the portal's metaproperties with the source each is mapped by, and each option's name and label.

- **Only a mapped field the blueprint has is written.** A Bynder value no mapping names is ignored, and so is a mapped field the blueprint lacks or a source with no value. A mapping entry that is not a field handle mapped to a known source (a mistyped source, say) is ignored with a warning in the log.
- **A value an editor entered or cleared is kept.** The mapper records what it wrote to each field under `bynder_mapped` in the asset's data, and writes a field again only while it still holds that value, or while it is empty and was never written.
- **Each value takes its field's shape.** A text, textarea or markdown field takes the values joined with a comma; a list or taggable field takes them as a list; a select, checkboxes, radio or button group field takes the values that match an option's key or label, ignoring case, and a select that allows custom values also takes the rest. Each value that matches no option is logged in a notice naming the container, the Bynder id and the field, and when none match the field is left as it is. A field of any other type (a toggle, a relationship, a date and so on) is left as it is, with a notice.

The utility links to the asset browser's test page (Utilities, then Bynder, then **Open the Bynder asset browser**), where the browser can be tried before a fieldtype embeds it: it searches Bynder by keyword, tag and type, pages through the results, and lists the Bynder ids of the assets chosen. It imports nothing. The page and the search it calls are routes of the utility, so the same permission covers them.

## License

MIT. See [`LICENSE`](LICENSE).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
