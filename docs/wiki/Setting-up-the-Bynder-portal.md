The add-on signs in to one Bynder portal with credentials a portal administrator creates, and can take change notices from it. This guide is the portal side of setup: the credentials, the scopes they need, and the webhook. Every address and value below is a placeholder; use your portal's own.

## Steps

1. **Choose how the add-on signs in.** Use the first that your portal allows:
   - **A permanent token.** Create one in the portal for an account that can read the assets the site should use. Set `BYNDER_PERMANENT_TOKEN`; the client id, secret and grant are then not needed.
   - **An OAuth app with the client-credentials grant.** Register an OAuth app in the portal and allow it the client-credentials grant. Set `BYNDER_CLIENT_ID` and `BYNDER_CLIENT_SECRET`, and leave `BYNDER_GRANT` at its default, `client_credentials`.
   - **An OAuth app with the authorization-code grant**, for a portal that allows only that grant. Set `BYNDER_CLIENT_ID`, `BYNDER_CLIENT_SECRET` and `BYNDER_GRANT=authorization_code`, then follow step 3.
2. **Give the credentials the scopes the add-on uses**: `asset:read` to search assets and download their files, and `meta.assetbank:read` to read metaproperties. An authorization-code app also needs `offline`, so the add-on keeps a refresh token and renews its access token without a new sign-in. The add-on writes nothing to Bynder, so it needs no write scope.
3. **For the authorization-code grant, register the redirect URI and sign in.** Open **Utilities**, then **Bynder**, in the Control Panel. It shows the redirect URI to add to the app, the Control Panel's `utilities/bynder/callback` route, such as `https://example.edu/cp/utilities/bynder/callback`. Add it to the app's redirect URIs, then choose **Sign in to Bynder** and sign in on the portal's page. The utility reports the sign-in.
4. **Set the portal address**: `BYNDER_DOMAIN` is the portal's host name, such as `example.bynder.com`, without `https://`.
5. **Optionally, send change notices to the webhook.** Set `BYNDER_WEBHOOK_SECRET` to a long random string, then subscribe this address to the portal's asset change notifications, which Bynder delivers through Amazon SNS:

   ```text
   https://example.edu/!/aether-bynder/webhook?secret=<the value of BYNDER_WEBHOOK_SECRET>
   ```

   SNS first sends a subscription confirmation. The add-on writes it to the log as `Bynder asked to confirm its webhook subscription; open the SubscribeURL to confirm it.`, with the `SubscribeURL`; open that address once to confirm the subscription. Without a webhook, the hourly scheduled sync (`BYNDER_SYNC_SCHEDULE`) still brings imported assets up to date.

**Note:** keep the credentials and the webhook secret in the host's `.env`, never in a repository or a published configuration file. The **Bynder** utility shows only whether each variable is set, never its value.

## Reference

- [Reference](Reference.md): `BYNDER_DOMAIN`, `BYNDER_PERMANENT_TOKEN`, `BYNDER_CLIENT_ID`, `BYNDER_CLIENT_SECRET`, `BYNDER_GRANT`, `BYNDER_WEBHOOK_SECRET` and `BYNDER_SYNC_SCHEDULE`, signing in with an authorization code, and the webhook.
