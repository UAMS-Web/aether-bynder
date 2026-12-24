The add-on's settings, in `config/aether-bynder.php`. Each is read from an environment variable. The portal address and the credentials have no default, so they stay in the host's `.env`.

| Key | Environment variable | Values | Default | Effect |
| --- | --- | --- | --- | --- |
| `domain` | `BYNDER_DOMAIN` | the portal's host name, such as `example.bynder.com` | none | The Bynder portal the add-on connects to. Required. |
| `client_id` | `BYNDER_CLIENT_ID` | an OAuth 2.0 client id | none | Identifies the portal's app registration. Required unless `permanent_token` is set. |
| `client_secret` | `BYNDER_CLIENT_SECRET` | an OAuth 2.0 client secret | none | Authenticates the app registration. Required unless `permanent_token` is set. |
| `permanent_token` | `BYNDER_PERMANENT_TOKEN` | a permanent token | none | Used in place of the client id and secret. Optional. |
| `container` | `BYNDER_CONTAINER` | an asset container handle | none | The asset container the add-on uses by default. Optional. |
| `retries` | `BYNDER_RETRIES` | a whole number, 0 or more | `3` | How many times a request is retried after a rate-limit (HTTP 429), a transient server error (HTTP 500, 502, 503 or 504) or a failed connection. |
| `backoff_ms` | `BYNDER_BACKOFF_MS` | a whole number of milliseconds | `1000` | The first wait before a retry; it doubles on each further retry, and a `Retry-After` header from Bynder takes its place. |

The **Bynder** utility in the Control Panel reports whether the connection is configured and lists each variable as set or not set, never its value. It links to the asset browser's test page, which searches Bynder by keyword, tags (separated by commas) and type, 24 assets a page, and lists the Bynder ids of the assets chosen; a failed search shows a message that names no setting, and the reason goes to the log as a warning.

## Example

```dotenv
# .env
BYNDER_DOMAIN=example.bynder.com
BYNDER_CLIENT_ID=your-client-id
BYNDER_CLIENT_SECRET=your-client-secret
BYNDER_CONTAINER=assets
```
