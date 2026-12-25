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

**Waits in a web request are bounded.** In a Control Panel or other web request no single wait before a retry is longer than 30 seconds: a doubling wait is cut to 30 seconds, and a `Retry-After` longer than that ends the request at once with the rate-limit or unavailable error, rather than holding it open past the web server's timeout. A console command or a queued job waits as long as Bynder asks. The 30 seconds are a chosen bound, not a measured Bynder limit.

**Signing in with an authorization code.** With `BYNDER_GRANT=authorization_code`, the **Bynder** utility shows whether someone has signed in, the redirect URI to register in the portal's app (the Control Panel's `utilities/bynder/callback` route), and a **Sign in to Bynder** link. The sign-in asks for the `offline`, `asset:read` and `meta.assetbank:read` scopes and carries a `state` value, kept in the session and used once; a return without it stores nothing. The refresh token is kept encrypted with the application key in the cache store, per portal and client, and replaced whenever Bynder sends a new one. Clearing the cache, changing the application key, or Bynder refusing the refresh token (HTTP 400 or 401) means signing in again. No code or token appears in a log, an error message or the utility.

**Importing an asset.** An import copies the original file (or the `derivative`) into the `container`, in the `folder`, through Statamic's asset API, and records the Bynder id as `bynder_id` in the asset's data. Importing an id again returns the asset already imported. The filename is the asset's name made safe (lowercase letters, digits and hyphens), or its id when the name gives nothing usable, numbered from `-2` when a file holds it. A failed download saves nothing, and a download may take five minutes. A download reaches only public addresses: its host, and the host of each of up to five redirects it follows, is looked up, and the import fails, saving nothing, when any address the host resolves to is loopback, private, link-local or otherwise reserved, or an IPv6 address in a NAT64 prefix, when the host does not resolve, or when the location is not an HTTP or HTTPS address with a plain ASCII host name. The request then connects to the address that was checked, unless a proxy set in the environment (`HTTPS_PROXY`, or `HTTP_PROXY` in a queue worker) carries it, in which case the proxy looks the host up again. Hosts are looked up for IPv4 addresses only. Only a file type Statamic allows to be uploaded is saved, and the container's source preset applies. Imports run on the queue: a `POST` to the utility's `imports` route with the Bynder id as `id` answers HTTP 202 with a `status` URL, which reports `queued`, `running`, `imported` (with the asset's `assetId`, `path`, `url` and `created`) or `failed` (with a `message`) for a day. Starting one needs the utility's permission and permission to upload to the container.

**Mapping metadata onto asset fields.** These two settings are not environment variables: publish `config/aether-bynder.php` to change them.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `mapping` | field handles mapped to sources | `title` from `name`, `caption` from `description` | Which Bynder value fills which field of the container's asset blueprint on import. |
| `container_mappings` | mappings keyed by container handle | none | A container's own mapping, laid over `mapping` field by field; a field mapped to `null` drops a default. |

A source is `name`, `description`, `copyright`, `tags`, or `property:<name>` for a metaproperty; `php artisan aether-bynder:metaproperties` lists the portal's metaproperties by source with their options. An entry naming any other source is ignored with a warning in the log. Only a mapped field the blueprint has is written. A value an editor entered or cleared is kept: what the mapper wrote is recorded under `bynder_mapped`, and a field is written again only while it still holds that value, or while it is empty and was never written. A text, textarea or markdown field takes the values joined with a comma; a list or taggable field takes them as a list; an option field (select, checkboxes, radio, button group) takes the values matching an option's key or label, ignoring case, plus the rest for a select that allows custom values, and logs a notice for each value matching no option, leaving the field as it is when none match. A field of any other type is left as it is, with a notice.

**Alt text and credit.** These settings are not environment variables either. Each rule names the asset field it fills, a `source` whose value is taken as finished, and a `fallback` whose value is written but flagged for review, each a source as `mapping` names them, or `null`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `alt` | `field`, `source` and `fallback`, or `null` | `alt` from no source, with `description` as the fallback | Fills the alt text, and flags a description used in its place. |
| `credit` | `field`, `source` and `fallback`, or `null` | `credit` from `copyright`, with no fallback | Fills the credit. |
| `review_field` | a toggle field's handle, or `null` | `null` | A toggle on the asset blueprint set on while the asset's alt text or credit needs review. |

A field a rule fills is left out of `mapping`, so the rule decides it alone; set a rule to `null` to turn it off and leave the field to `mapping`, with nothing flagged. A value from the `fallback`, and a field that neither source fills, is flagged: the asset's data lists `alt`, `credit` or both under `bynder_review`, and the `review_field` toggle is set on where the blueprint has it. A value an editor entered or cleared is kept, as for `mapping`. Saving the asset with the field holding text other than what the add-on wrote clears its flag, and a later import that finds the `source` clears it too. The **Bynder** utility lists the imported assets that need review, with a link to each and what each needs.

**The Bynder asset field.** Add a field of type `bynder_asset` (**Bynder Asset** in the fieldtype picker) to a blueprint. Its one setting, `max_files`, is the most assets it holds: `1` makes a field that stores one asset id, and an empty value sets no limit. **Browse Bynder** on the field opens the asset browser; each asset chosen is imported as above, or the asset already imported is reused, and the field gains the Statamic asset once its import finishes. A choice past `max_files` is cut to what fits. A failed import shows its message and leaves the field as it was. The field stores asset ids (`container::path`), so a template reads it like any asset field: the asset for a field that holds one, and a list of assets otherwise; an asset deleted since is left out. Choosing an asset uses the utility's import routes, so an editor needs the `access bynder utility` permission and permission to upload to the import container.

The **Bynder** utility in the Control Panel reports whether the connection is configured and lists each variable as set or not set, never its value. It links to the asset browser's test page, which searches Bynder by keyword, tags (separated by commas) and type, 24 assets a page, and lists the Bynder ids of the assets chosen; a failed search shows a message that names no setting, and the reason goes to the log as a warning.

## Example

```dotenv
# .env
BYNDER_DOMAIN=example.bynder.com
BYNDER_CLIENT_ID=your-client-id
BYNDER_CLIENT_SECRET=your-client-secret
BYNDER_CONTAINER=assets
```
