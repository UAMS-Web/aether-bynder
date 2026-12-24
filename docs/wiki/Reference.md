The add-on's settings, in `config/aether-bynder.php`. Each is read from an environment variable and none has a default, so the portal address and the credentials stay in the host's `.env`.

| Key | Environment variable | Values | Default | Effect |
| --- | --- | --- | --- | --- |
| `domain` | `BYNDER_DOMAIN` | the portal's host name, such as `example.bynder.com` | none | The Bynder portal the add-on connects to. Required. |
| `client_id` | `BYNDER_CLIENT_ID` | an OAuth 2.0 client id | none | Identifies the portal's app registration. Required unless `permanent_token` is set. |
| `client_secret` | `BYNDER_CLIENT_SECRET` | an OAuth 2.0 client secret | none | Authenticates the app registration. Required unless `permanent_token` is set. |
| `permanent_token` | `BYNDER_PERMANENT_TOKEN` | a permanent token | none | Used in place of the client id and secret. Optional. |
| `container` | `BYNDER_CONTAINER` | an asset container handle | none | The asset container the add-on uses by default. Optional. |

The **Bynder** utility in the Control Panel reports whether the connection is configured and lists each variable as set or not set, never its value.

## Example

```dotenv
# .env
BYNDER_DOMAIN=example.bynder.com
BYNDER_CLIENT_ID=your-client-id
BYNDER_CLIENT_SECRET=your-client-secret
BYNDER_CONTAINER=assets
```
