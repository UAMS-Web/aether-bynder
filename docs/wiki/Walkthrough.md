By the end of this page a blank Statamic site will be connected to a Bynder portal, and an entry will show an image imported from Bynder.

It assumes a Statamic 6 site with a user who can sign in to the Control Panel as a super user, and Bynder credentials from [Setting up the Bynder portal](Setting-up-the-Bynder-portal.md).

## 1. Install the add-on

Run `composer require uams-web/aether-bynder`, as [Installation (README)](https://github.com/UAMS-Web/aether-bynder#installation) describes. **Utilities**, then **Bynder**, now appears in the Control Panel, reporting that the connection is not configured.

## 2. Create the asset container imports go into

In the Control Panel, open **Assets** and create a container, such as one with the handle `bynder` on the `public` disk. Its asset blueprint decides what an import fills: by default the `title` field from the Bynder name, `caption` from the description, `alt` from the description (flagged for review) and `credit` from the copyright. Add any of the `caption`, `alt` and `credit` fields the blueprint lacks, as **Text** or **Textarea** fields, to have them filled; a field the blueprint lacks is skipped.

## 3. Connect to Bynder

Add the portal address, the credentials and the container to the site's `.env`:

```dotenv
BYNDER_DOMAIN=example.bynder.com
BYNDER_CLIENT_ID=your-client-id
BYNDER_CLIENT_SECRET=your-client-secret
BYNDER_CONTAINER=bynder
```

Use `BYNDER_PERMANENT_TOKEN=your-permanent-token` in place of the client id and secret where the portal gives a permanent token. Reload **Utilities**, then **Bynder**: it reports the connection configured, and lists each variable as set or not set. For a portal that allows only the authorization-code grant, sign in from this page as [Setting up the Bynder portal](Setting-up-the-Bynder-portal.md) describes.

## 4. Try a search

On the utility, choose **Open the Bynder asset browser** and search for a keyword. Bynder's assets appear, 24 to a page. A message in place of the results, such as `Bynder did not accept the add-on's sign-in.`, has an entry in [Troubleshooting](Troubleshooting.md).

## 5. Run a queue worker

Imports run on Laravel's queue. With the `sync` queue connection they run in the request; with any other, start a worker, such as `php artisan queue:work`, and keep it running, or an import stays `queued`.

## 6. Add a Bynder asset field to a blueprint

Edit a collection's blueprint, such as the `pages` collection's, and add a field of type **Bynder Asset**. Set **Max Files** to `1` for one image.

## 7. Import an image into an entry

Edit an entry of that collection, choose **Browse Bynder** on the field, and choose an image. The field shows the image once its import finishes, and the asset appears in the `bynder` container with its title, caption, alt text and credit filled. Save the entry. A template reads the field like any asset field, such as `{{ hero_image }}<img src="{{ url }}" alt="{{ alt }}">{{ /hero_image }}`.

**Note:** an editor who is not a super user needs the `access bynder utility` permission and permission to upload to the `bynder` container. [Reference](Reference.md#permissions) lists both.

## Go further

- [Setting up the Bynder portal](Setting-up-the-Bynder-portal.md): credentials, scopes and the webhook that keeps imports current.
- [Reference](Reference.md): every setting, the mapping of metadata onto fields, alt text and credit, permissions and commands.
- [Troubleshooting](Troubleshooting.md): each message the add-on shows, its cause and its fix.
