The add-on's settings, in `config/aether-bynder.php`. Each in the first table is read from an environment variable; to change the others, publish the file with `php artisan vendor:publish --tag=aether-bynder-config`. The portal address and the credentials have no default, so they stay in the host's `.env`.

| Key | Environment variable | Values | Default | Effect |
| --- | --- | --- | --- | --- |
| `domain` | `BYNDER_DOMAIN` | the portal's host name, such as `example.bynder.com` | none | The Bynder portal the add-on connects to. Required. |
| `client_id` | `BYNDER_CLIENT_ID` | an OAuth 2.0 client id | none | Identifies the portal's app registration. Required unless `permanent_token` is set. |
| `client_secret` | `BYNDER_CLIENT_SECRET` | an OAuth 2.0 client secret | none | Authenticates the app registration. Required unless `permanent_token` is set. |
| `permanent_token` | `BYNDER_PERMANENT_TOKEN` | a permanent token | none | Used in place of the client id and secret. Optional. |
| `container` | `BYNDER_CONTAINER` | an asset container handle | none | The asset container the add-on uses by default, and imports into. Optional, but an import needs it. |
| `folder` | `BYNDER_FOLDER` | a folder path in that container | none | The folder an imported asset is saved in; without it, the container's root. |
| `derivative` | `BYNDER_DERIVATIVE` | a Bynder thumbnail name, such as `webimage` | none | The derivative imported in place of the original file; without it, the original. |
| `grant` | `BYNDER_GRANT` | `client_credentials` or `authorization_code` | `client_credentials` | How the client id and secret sign in when no permanent token is set; `authorization_code` is for a portal that allows only that grant, and needs a person to sign in from the Bynder utility. |
| `retries` | `BYNDER_RETRIES` | a whole number, 0 or more | `3` | How many times a request is retried after a rate-limit (HTTP 429), a transient server error (HTTP 500, 502, 503 or 504) or a failed connection. |
| `backoff_ms` | `BYNDER_BACKOFF_MS` | a whole number of milliseconds | `1000` | The first wait before a retry; it doubles on each further retry, and a `Retry-After` header from Bynder takes its place. |
| `webhook_secret` | `BYNDER_WEBHOOK_SECRET` | a long random string | none | The shared secret a Bynder change notice carries; without it the webhook refuses every notice. |
| `sync_schedule` | `BYNDER_SYNC_SCHEDULE` | a cron expression, or empty | `0 * * * *` | When the scheduler runs `aether-bynder:sync`; empty leaves the sync to the webhook and to runs by hand. An expression that is not one schedules nothing and logs a warning. |

**Waits in a web request are bounded.** In a Control Panel or other web request no single wait before a retry is longer than 30 seconds: a doubling wait is cut to 30 seconds, and a `Retry-After` longer than that ends the request at once with the rate-limit or unavailable error, rather than holding it open past the web server's timeout. A console command or a queued job waits as long as Bynder asks. The 30 seconds are a chosen bound, not a measured Bynder limit.

**Signing in with an authorization code.** With `BYNDER_GRANT=authorization_code`, the **Bynder** utility shows whether someone has signed in, the redirect URI to register in the portal's app (the Control Panel's `utilities/bynder/callback` route), and a **Sign in to Bynder** link. The sign-in asks for the `offline`, `asset:read` and `meta.assetbank:read` scopes and carries a `state` value, kept in the session and used once; a return without it stores nothing. The refresh token is kept encrypted with the application key in the cache store, per portal and client, and replaced whenever Bynder sends a new one. Requests that need a new access token at the same time take turns under a lock in the same cache store, so one refreshes and the others use its access token; a request gives up after waiting 10 seconds. The `apc`, `session` and `storage` cache stores offer no locks, and with them requests refresh without taking turns. Clearing the cache, changing the application key, or Bynder refusing the refresh token (HTTP 400 or 401) means signing in again. No code or token appears in a log, an error message or the utility.

**Importing an asset.** An import copies the original file (or the `derivative`) into the `container`, in the `folder`, through Statamic's asset API, so the asset's metadata is written and Statamic's upload events fire, and records the Bynder id as `bynder_id` in the asset's data. Importing an id again returns the asset already imported, and two imports of one id never run at once. The filename is the asset's name made safe (lowercase letters, digits and hyphens, so `Campus Aerial (final)` becomes `campus-aerial-final.jpg`), or its id when the name gives nothing usable, numbered from `-2` when a file holds it. A failed download saves nothing: the file is downloaded to a temporary file first, which is removed whatever happens. A download may take five minutes. A download reaches only public addresses: its host, and the host of each of up to five redirects it follows, is looked up, and the import fails, saving nothing, when any address the host resolves to is loopback, private, link-local or otherwise reserved, or an IPv6 address in a NAT64 prefix, when the host does not resolve, or when the location is not an HTTP or HTTPS address with a plain ASCII host name. The request then connects to the address that was checked, unless a proxy set in the environment (`HTTPS_PROXY`, or `HTTP_PROXY` in a queue worker) carries it, in which case the proxy looks the host up again. Hosts are looked up for IPv4 addresses only. Only a file type Statamic allows to be uploaded is saved (the list a Control Panel upload is checked against, with `statamic.assets.additional_uploadable_extensions`), and the container's source preset applies. Imports run on the queue: a `POST` to the utility's `imports` route with the Bynder id as `id` answers HTTP 202 with a `status` URL, which reports `queued`, `running`, `imported` (with the asset's `assetId`, `path`, `url` and `created`) or `failed` (with a `message`) for a day. Starting one needs the utility's permission and permission to upload to the container. The file is described through the `UAMSWeb\Aether\Bynder\Import\ImportSource` interface, so another source can be bound in its place.

**Mapping metadata onto asset fields.** These two settings are not environment variables: publish `config/aether-bynder.php` to change them.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `mapping` | field handles mapped to sources | `title` from `name`, `caption` from `description` | Which Bynder value fills which field of the container's asset blueprint on import. |
| `container_mappings` | mappings keyed by container handle | none | A container's own mapping, laid over `mapping` field by field; a field mapped to `null` drops a default. |

For example, to fill an `images` container's `creator` field from a metaproperty and leave its `title` unmapped:

```php
'container_mappings' => [
    'images' => ['creator' => 'property:photographer', 'title' => null],
],
```

A source is `name`, `description`, `copyright`, `tags`, or `property:<name>` for a metaproperty; `php artisan aether-bynder:metaproperties` lists the portal's metaproperties by source with their options. An entry naming any other source is ignored with a warning in the log. Only a mapped field the blueprint has is written. A value an editor entered or cleared is kept: what the mapper wrote is recorded under `bynder_mapped`, and a field is written again only while it still holds that value, or while it is empty and was never written. A text, textarea or markdown field takes the values joined with a comma; a list or taggable field takes them as a list; an option field (select, checkboxes, radio, button group) takes the values matching an option's key or label, ignoring case, plus the rest for a select that allows custom values, and logs a notice for each value matching no option, leaving the field as it is when none match. A field of any other type is left as it is, with a notice.

**Alt text and credit.** These settings are not environment variables either. Each rule names the asset field it fills, a `source` whose value is taken as finished, and a `fallback` whose value is written but flagged for review, each a source as `mapping` names them, or `null`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `alt` | `field`, `source` and `fallback`, or `null` | `alt` from no source, with `description` as the fallback | Fills the alt text, and flags a description used in its place. |
| `credit` | `field`, `source` and `fallback`, or `null` | `credit` from `copyright`, with no fallback | Fills the credit. |
| `review_field` | a toggle field's handle, or `null` | `null` | A toggle on the asset blueprint set on while the asset's alt text or credit needs review. |

A field a rule fills is left out of `mapping`, so the rule decides it alone; set a rule to `null` to turn it off and leave the field to `mapping`, with nothing flagged. A value from the `fallback`, and a field that neither source fills, is flagged: the asset's data lists `alt`, `credit` or both under `bynder_review`, and the `review_field` toggle is set on where the blueprint has it. A value an editor entered or cleared is kept, as for `mapping`. Saving the asset with the field holding text other than what the add-on wrote clears its flag, and a later import that finds the `source` clears it too. The **Bynder** utility lists the imported assets that need review, with a link to each and what each needs.

**The Bynder asset field.** Add a field of type `bynder_asset` (**Bynder Asset** in the fieldtype picker) to a blueprint. Its one setting, `max_files`, is the most assets it holds: `1` makes a field that stores one asset id, and an empty value sets no limit. **Browse Bynder** on the field opens the asset browser; each asset chosen is imported as above, or the asset already imported is reused, and the field gains the Statamic asset once its import finishes. A choice past `max_files` is cut to what fits. A failed import shows its message and leaves the field as it was. The field stores asset ids (`container::path`), so a template reads it like any asset field: the asset for a field that holds one, and a list of assets otherwise; an asset deleted since is left out. Choosing an asset uses the utility's import routes, so an editor needs the `access bynder utility` permission and permission to upload to the import container.

**Browse Bynder in an assets field.** A standard **Assets** field whose container is the import container (`BYNDER_CONTAINER`) shows a **Browse Bynder** button in its header, beside Statamic's own field actions; an assets field on any other container shows none. Choosing assets there imports each one as above, then adds the imported assets to the field's value, cut to what fits under the field's **Max Files**. The button shows only to an editor with the `access bynder utility` permission and permission to upload to the container, only on a field that allows uploads and has no dynamic folder, and only while the field has room for another asset. An imported asset is saved in `BYNDER_FOLDER`, not in the field's own folder. A failed import shows its message as an error notice and adds nothing; the assets imported alongside it are still added. No setting turns it on: it follows the import container.

**Keeping imports current.** `php artisan aether-bynder:sync` checks each imported asset against its Bynder record. When Bynder's modification date differs from the one recorded at the last sync, the container's mapping is written again, keeping a value an editor entered or cleared, and the alt text and credit are filled by their own rules and flagged for review, as on import. When the file itself was replaced in Bynder, the sync first brings in the new file under the same path, keeping the asset's id and data, and records the result as replaced. It tells a new file by the id Bynder gives the original's active file version, or by the original's size in bytes when Bynder lists no versions, or by the URL of the derivative `BYNDER_DERIVATIVE` names, recorded at import as `bynder_file`. A replacement is noticed whatever its size while Bynder lists file versions; going by size alone, a replacement of the same size is not, and re-importing the asset brings it in. The download goes through the same checks as an import. A file of another type than the asset's (a `.png` replacing a `.jpg`) is not brought in, since the path would no longer match the file. When the new file cannot be brought in, the old file and the fields are kept and the sync is recorded as failed, so the next run tries again. An asset imported before this was recorded, recorded by size before Bynder listed file versions, or imported under another `BYNDER_DERIVATIVE` setting, takes the current version, size or URL as its own on its next sync, downloading nothing; changing `BYNDER_DERIVATIVE` does not replace the files already imported. An asset Bynder no longer has is recorded as withdrawn, and one Bynder archived as archived; neither is deleted, and its fields are left as they are. The record, under `bynder_sync` in the asset's data, holds when the asset was last brought up to date, the Bynder modification date, and the result; a run that finds nothing new saves nothing, so running it twice is safe. `--id=<bynder id>` limits a run to the assets of those ids, and `--force` writes the mapping even when Bynder reports no change. The command fails when the connection is not configured or an asset fails to sync, and logs each failure with the asset's container, path and Bynder id. The scheduler runs it on `sync_schedule`, one run at a time; the host's scheduler must be running (`php artisan schedule:work`, or a cron entry for `schedule:run`). The command asks Bynder for each imported asset in turn, so a library of thousands of assets makes thousands of requests a run.

**The webhook.** A Bynder change notice sent to `POST /!/aether-bynder/webhook` with the secret in the `X-Bynder-Webhook-Secret` header, or as `?secret=` on the URL, queues a sync of the asset it names, writing the mapping whatever the modification date. The body is an Amazon SNS envelope whose `Message` is JSON naming the asset as `media_id`, `mediaId` or `id`, or that JSON on its own. A wrong or missing secret is refused with HTTP 401, a notice naming no asset with HTTP 422, and a subscription confirmation is written to the log, with its `SubscribeURL`, for you to open, rather than followed. A secret in the URL is written to web server access logs; prefer the header where the sender can set one. The route accepts 120 requests a minute.

## Permissions

The add-on defines one permission of its own, through Statamic's utility; an import also needs Statamic's own upload permission. Grant both to a role under **Users**, then **Permissions**, in the Control Panel.

| Permission | Granted by | What it allows |
| --- | --- | --- |
| `access bynder utility` | **Utilities**, then **Bynder** | Opening the **Bynder** utility and the asset browser's test page, searching Bynder, signing in with an authorization code, starting an import and reading its status, and choosing assets in a **Bynder Asset** field or through **Browse Bynder** in an assets field. |
| `upload {container} assets` | **Assets**, for the container `BYNDER_CONTAINER` names | Saving the imported file: an import, from the utility's routes, a **Bynder Asset** field or **Browse Bynder** in an assets field, is refused without it. |

A super user holds every permission. The webhook needs no permission: it is checked by `BYNDER_WEBHOOK_SECRET` instead.

## Commands

| Command | What it does |
| --- | --- |
| `php artisan aether-bynder:metaproperties` | Lists the portal's metaproperties with the source `mapping` names each by, and each option's name and label. |
| `php artisan aether-bynder:sync` | Brings imported assets up to date with Bynder, as *Keeping imports current* above describes; `--id=<bynder id>` limits it to those ids, and `--force` writes the mapping whatever the modification date. |

## The Bynder utility

The connection is configured once `BYNDER_DOMAIN` is set together with either `BYNDER_PERMANENT_TOKEN` or both `BYNDER_CLIENT_ID` and `BYNDER_CLIENT_SECRET`. The **Bynder** utility in the Control Panel (**Utilities**, then **Bynder**) reports whether it is and lists each variable as set or not set, never its value. It links to the asset browser's test page, which searches Bynder by keyword, tags (separated by commas) and type, 24 assets a page, and lists the Bynder ids of the assets chosen, importing nothing; a failed search shows a message that names no setting, and the reason goes to the log as a warning.

## Example

```dotenv
# .env
BYNDER_DOMAIN=example.bynder.com
BYNDER_CLIENT_ID=your-client-id
BYNDER_CLIENT_SECRET=your-client-secret
BYNDER_CONTAINER=assets
```
