The add-on copies every file it imports into a Statamic asset container. It never stores only a reference to Bynder's delivery network and serves the file from there. This page compares the two ways an add-on like this could work, and a mix of both, and says why copying is the one supported.

## The options

- **Copy only (supported).** The import downloads the file into the import container. The site serves it, Glide manipulates it, and Statamic stores its metadata, as for an upload.
- **Reference only.** The asset would hold a Bynder id and a Bynder URL, and the site would link to Bynder's copy. No file would be downloaded.
- **Per-field choice.** Copy by default, with a reference allowed for named fields or containers.

## Comparison

| | Copy only | Reference only | Per-field choice |
| --- | --- | --- | --- |
| Performance | served by the site and its cache, Glide sizes cached | every view fetches from Bynder's network | depends on the field |
| Availability | independent of Bynder once imported | a Bynder outage or URL change breaks pages | referenced fields depend on Bynder |
| Image manipulation | Glide presets, focal point and crops work | none: Glide cannot read a file it does not hold | only on copied fields |
| Licensing | the copy stays when usage rights end in Bynder; an editor removes it | access follows Bynder's rights at once | split between the two rules |
| Withdrawn or archived in Bynder | the sync records it, the copy and pages keep working | the file disappears and pages break | split |
| Replaced file in Bynder | picked up by the next sync | at once | split |
| Storage | one copy per imported asset | none | only copied fields |
| Code and tests | one path | one path, and no Glide | both paths, two behaviors to test |

## Why copying

A copied file behaves like any other Statamic asset: Glide, caching, focal points and the site's own delivery all keep working, and a page does not depend on Bynder being reachable. The costs are storage and a delay before a replaced file arrives, which the scheduled sync and the webhook cover (see [Keeping imports current](Reference.md)).

A reference would make Statamic unable to manipulate or cache the file, and a withdrawn asset would break every page that uses it. A per-field choice would carry both behaviors, at the most code and testing, while no field yet needs a live reference.

## Licensing and withdrawn assets

Because the copy stays, ending an asset's usage rights in Bynder does not take it off the site. A sync records a withdrawn or archived Bynder asset under `bynder_sync`, which the **Bynder** utility shows, and leaves the Statamic asset in place, so an editor decides whether to replace it or remove it.

## If a field needs a live reference

File an issue naming the field and why a copy will not do. A reference mode is built only for a real need, and was decided against as the default in [#11](https://github.com/UAMS-Web/aether-bynder/issues/11).
