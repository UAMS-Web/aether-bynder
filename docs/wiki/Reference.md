The add-on's settings, in `config/aether-bynder.php`. Each is read from an environment variable. The portal address and the credentials have no default, so they stay in the host's `.env`.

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

**Signing in with an authorization code.** With `BYNDER_GRANT=authorization_code`, the **Bynder** utility shows whether someone has signed in, the redirect URI to register in the portal's app (the Control Panel's `utilities/bynder/callback` route), and a **Sign in to Bynder** link. The sign-in asks for the `offline`, `asset:read` and `meta.assetbank:read` scopes and carries a `state` value, kept in the session and used once; a return without it stores nothing. The refresh token is kept encrypted with the application key in the cache store, per portal and client, and replaced whenever Bynder sends a new one. Clearing the cache, changing the application key, or Bynder refusing the refresh token (HTTP 400 or 401) means signing in again. No code or token appears in a log, an error message or the utility.

**Importing an asset.** An import copies the original file (or the `derivative`) into the `container`, in the `folder`, through Statamic's asset API, and records the Bynder id as `bynder_id` in the asset's data. Importing an id again returns the asset already imported. The filename is the asset's name made safe (lowercase letters, digits and hyphens), or its id when the name gives nothing usable, numbered from `-2` when a file holds it. A failed download saves nothing, and a download may take five minutes. Only a file type Statamic allows to be uploaded is saved, and the container's source preset applies. Imports run on the queue: a `POST` to the utility's `imports` route with the Bynder id as `id` answers HTTP 202 with a `status` URL, which reports `queued`, `running`, `imported` (with the asset's `assetId`, `path`, `url` and `created`) or `failed` (with a `message`) for a day. Starting one needs the utility's permission and permission to upload to the container.

**Mapping metadata onto asset fields.** These two settings are not environment variables: publish `config/aether-bynder.php` to change them.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `mapping` | field handles mapped to sources | `title` from `name`, `caption` from `description` | Which Bynder value fills which field of the container's asset blueprint on import. |
| `container_mappings` | mappings keyed by container handle | none | A container's own mapping, laid over `mapping` field by field; a field mapped to `null` drops a default. |

A source is `name`, `description`, `copyright`, `tags`, or `property:<name>` for a metaproperty; `php artisan aether-bynder:metaproperties` lists the portal's metaproperties by source with their options. An entry naming any other source is ignored with a warning in the log. Only a mapped field the blueprint has is written. A value an editor entered or cleared is kept: what the mapper wrote is recorded under `bynder_mapped`, and a field is written again only while it still holds that value, or while it is empty and was never written. A text, textarea or markdown field takes the values joined with a comma; a list or taggable field takes them as a list; an option field (select, checkboxes, radio, button group) takes the values matching an option's key or label, ignoring case, plus the rest for a select that allows custom values, and logs a notice for each value matching no option, leaving the field as it is when none match. A field of any other type is left as it is, with a notice.

**Keeping imports current.** `php artisan aether-bynder:sync` checks each imported asset against its Bynder record. When Bynder's modification date differs from the one recorded at the last sync, the container's mapping is written again, keeping a value an editor entered or cleared, as on import. An asset Bynder no longer has is recorded as withdrawn, and one Bynder archived as archived; neither is deleted, and its fields are left as they are. The record, under `bynder_sync` in the asset's data, holds when the asset was last brought up to date, the Bynder modification date, and the result; a run that finds nothing new saves nothing, so running it twice is safe. `--id=<bynder id>` limits a run to the assets of those ids, and `--force` writes the mapping even when Bynder reports no change. The command fails when the connection is not configured or an asset fails to sync, and logs each failure with the asset's container, path and Bynder id. The scheduler runs it on `sync_schedule`, one run at a time; the host's scheduler must be running (`php artisan schedule:work`, or a cron entry for `schedule:run`). The command asks Bynder for each imported asset in turn, so a library of thousands of assets makes thousands of requests a run.

**The webhook.** A Bynder change notice sent to `POST /!/aether-bynder/webhook` with the secret in the `X-Bynder-Webhook-Secret` header, or as `?secret=` on the URL, queues a sync of the asset it names, writing the mapping whatever the modification date. The body is an Amazon SNS envelope whose `Message` is JSON naming the asset as `media_id`, `mediaId` or `id`, or that JSON on its own. A wrong or missing secret is refused with HTTP 401, a notice naming no asset with HTTP 422, and a subscription confirmation is written to the log, with its `SubscribeURL`, for you to open, rather than followed. A secret in the URL is written to web server access logs; prefer the header where the sender can set one. The route accepts 120 requests a minute.

The **Bynder** utility in the Control Panel reports whether the connection is configured and lists each variable as set or not set, never its value. It links to the asset browser's test page, which searches Bynder by keyword, tags (separated by commas) and type, 24 assets a page, and lists the Bynder ids of the assets chosen; a failed search shows a message that names no setting, and the reason goes to the log as a warning.

## Example

```dotenv
# .env
BYNDER_DOMAIN=example.bynder.com
BYNDER_CLIENT_ID=your-client-id
BYNDER_CLIENT_SECRET=your-client-secret
BYNDER_CONTAINER=assets
```
