One entry per symptom, as you meet it: the message or behavior, its cause, and the fix. Messages an editor sees name no setting; the log, at `warning` level, holds the full reason.

- [The asset browser says Bynder is not set up yet](#the-asset-browser-says-bynder-is-not-set-up-yet)
- [The asset browser says Bynder did not accept the sign-in](#the-asset-browser-says-bynder-did-not-accept-the-sign-in)
- [Nobody has signed in yet](#nobody-has-signed-in-yet)
- [Bynder is handling too many requests](#bynder-is-handling-too-many-requests)
- [Bynder could not be reached](#bynder-could-not-be-reached)
- [An import stays queued](#an-import-stays-queued)
- [An import fails because no container is set](#an-import-fails-because-no-container-is-set)
- [An import fails because Bynder could not provide the asset](#an-import-fails-because-bynder-could-not-provide-the-asset)
- [An import fails because the file type is not allowed](#an-import-fails-because-the-file-type-is-not-allowed)
- [An import fails because the asset has no such derivative](#an-import-fails-because-the-asset-has-no-such-derivative)
- [An import fails because the file could not be downloaded](#an-import-fails-because-the-file-could-not-be-downloaded)
- [An import fails because the file is not served from a public address](#an-import-fails-because-the-file-is-not-served-from-a-public-address)
- [The webhook answers HTTP 401](#the-webhook-answers-http-401)
- [Fixed](#fixed)

## The asset browser says Bynder is not set up yet

The browser shows `Bynder is not set up yet. Ask an administrator to check the Bynder utility.`

**Cause:** `BYNDER_DOMAIN` is not set, or neither `BYNDER_PERMANENT_TOKEN` nor both `BYNDER_CLIENT_ID` and `BYNDER_CLIENT_SECRET` are.

**Fix:** open **Utilities**, then **Bynder**, which lists each variable as set or not set, and set the missing ones in `.env`. Where the configuration is cached, run `php artisan config:clear` or `php artisan config:cache` after the change.

## The asset browser says Bynder did not accept the sign-in

The browser shows `Bynder did not accept the add-on's sign-in. Ask an administrator to check the Bynder utility.`, and the log holds a line such as:

```text
local.WARNING: The Bynder asset browser could not search: Bynder's token endpoint refused it with HTTP 401. Check BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.
```

or `Bynder refused the request for <path> with HTTP 403. Check <the credentials> and the scopes the portal grants them.`

**Cause:** the token endpoint refused the client id and secret, or the portal accepted them (or the permanent token) but they lack a scope the request needs.

**Fix:** check the credentials the message names (`BYNDER_PERMANENT_TOKEN`, or `BYNDER_CLIENT_ID` and `BYNDER_CLIENT_SECRET`) against the portal's app or token, and give the credentials the `asset:read` and `meta.assetbank:read` scopes, as [Setting up the Bynder portal](Setting-up-the-Bynder-portal.md) describes. A portal that allows only the authorization-code grant refuses the client-credentials grant: set `BYNDER_GRANT=authorization_code` and sign in from the utility.

## Nobody has signed in yet

The log holds `Bynder is set to sign in with an authorization code, and nobody has signed in yet. Sign in from the Bynder utility.`, or `Bynder's token endpoint refused the stored sign-in with HTTP 400. Sign in again from the Bynder utility.`

**Cause:** with `BYNDER_GRANT=authorization_code`, the add-on needs a person's sign-in, and it has none: nobody signed in, the cache that held the refresh token was cleared, the application key changed, or Bynder refused the refresh token.

**Fix:** open **Utilities**, then **Bynder**, and choose **Sign in to Bynder**. A sign-in that fails on the way back logs `Bynder sign-in failed:` with the reason; check the redirect URI registered for the app and that the app may grant the `offline` scope.

## Bynder is handling too many requests

The browser shows `Bynder is handling too many requests. Try again in a few minutes.`, and the log holds `Bynder rate-limited the request for <path> after 3 retries. Bynder pauses a client that exceeds its limit; try again in a few minutes.`

**Cause:** Bynder answered HTTP 429 more times than `BYNDER_RETRIES` allows, or, in a web request, asked for a wait longer than the 30 seconds a web request waits. Bynder pauses a client that exceeds its limit for a while. Each retry is logged as `Bynder answered HTTP 429 for <path>; retry 1 of 3 in 1000 ms.`

**Fix:** wait a few minutes and try again. Where it recurs, look for something else using the same credentials, such as a frequent `BYNDER_SYNC_SCHEDULE` or another site; raise `BYNDER_RETRIES` or `BYNDER_BACKOFF_MS` for console commands and queued work.

## Bynder could not be reached

The browser shows `Bynder could not be reached. Try again shortly.`, and the log holds `Bynder was unavailable for <path> after 3 retries (last: HTTP 503).`, or `(last: no connection)`.

**Cause:** Bynder answered with a server error (HTTP 500, 502, 503 or 504), or the connection failed, on every attempt.

**Fix:** check that the server can reach `https://<BYNDER_DOMAIN>` and that the portal is up, then try again.

## An import stays queued

A **Bynder Asset** field keeps waiting after an asset is chosen, and the import's status stays `queued`.

**Cause:** imports run on Laravel's queue, and no worker is taking jobs from it.

**Fix:** start a worker, such as `php artisan queue:work`, under a process manager that keeps it running, or use the `sync` queue connection to run each import in its request.

## An import fails because no container is set

The import fails with `No asset container is set for Bynder imports. Set BYNDER_CONTAINER to the handle of one.`, or `The asset container <handle> that BYNDER_CONTAINER names does not exist.`

**Cause:** `BYNDER_CONTAINER` is unset, or names no container.

**Fix:** set `BYNDER_CONTAINER` to the handle of an existing asset container, as shown under **Assets** in the Control Panel.

## An import fails because Bynder could not provide the asset

The field shows `Bynder could not provide this asset, so nothing was saved. The log has the details.`, and the log holds `Bynder import failed:` followed by the reason.

**Cause:** the request to Bynder failed: one of the sign-in, rate-limit or availability failures above, `Bynder found nothing at <path>.` for an asset removed since it was chosen, or a missing setting.

**Fix:** read the reason in the log, and follow the entry above that matches it.

## An import fails because the file type is not allowed

The import fails with `The file of the Bynder asset <id> is a .<extension> file, which Statamic does not allow to be uploaded. Nothing was saved.`

**Cause:** Statamic accepts only the file types an upload accepts.

**Fix:** where the type is wanted, add its extension to `statamic.assets.additional_uploadable_extensions`; otherwise choose another asset, or set `BYNDER_DERIVATIVE` to a derivative of an allowed type.

## An import fails because the asset has no such derivative

The import fails with `The Bynder asset <id> has no <derivative> derivative, which BYNDER_DERIVATIVE names.`

**Cause:** `BYNDER_DERIVATIVE` names a thumbnail this asset does not have, such as an image derivative for a document.

**Fix:** set `BYNDER_DERIVATIVE` to a derivative every asset the site imports has, or leave it unset to import the original file.

## An import fails because the file could not be downloaded

The import fails with `The file of the Bynder asset <id> could not be downloaded (HTTP 403). Nothing was saved.`, or `(no connection)`.

**Cause:** the address Bynder gave for the file refused the download, or the server could not connect to it within five minutes.

**Fix:** check that the server can reach the storage host the log names, and that the account the credentials belong to may download the asset's original (or the derivative). Try the import again.

## An import fails because the file is not served from a public address

The import's status is `failed`, with a message such as:

```text
The file of the Bynder asset <id> is served from <host>, which is not a public address, so it was not downloaded. Nothing was saved.
```

**Cause:** Bynder answered with a download location, or the location redirected, to a host that resolves to a loopback, private, link-local or otherwise reserved address. An import downloads only from public addresses, so a portal's answer cannot make the server fetch from its own network. A message ending `which could not be resolved` means the host name did not resolve to an IPv4 address, and one naming `a location that is not an HTTP or HTTPS address with a plain host name` means the address itself was refused.

**Fix:** check that the server resolves the named host the way the public internet does. A DNS server or `hosts` entry that points a Bynder or storage host at an internal address, such as a caching proxy, triggers this refusal; resolve the host to its public address instead.

## The webhook answers HTTP 401

Bynder's change notices are refused with `{"message":"Unauthorized."}` and HTTP 401, and imported assets change only on the scheduled sync.

**Cause:** the notice carries no secret, or one that differs from `BYNDER_WEBHOOK_SECRET`; every notice is refused while `BYNDER_WEBHOOK_SECRET` is unset.

**Fix:** set `BYNDER_WEBHOOK_SECRET`, and subscribe the webhook with the same value as `?secret=` on the URL or in the `X-Bynder-Webhook-Secret` header, as [Setting up the Bynder portal](Setting-up-the-Bynder-portal.md) describes.

## Fixed

Problems fixed in a release stay here, with the release that fixed them, instead of being deleted.
