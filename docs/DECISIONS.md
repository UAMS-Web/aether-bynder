# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently relitigating a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `.claude/skills/decision-log/scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

```markdown
## YYYY-MM-DD: <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the GitHub issue holding the full reasoning>
```

---

## 2026-10-14: Started from the add-on template (repository setup)

**Decision.** This repository started from `UAMS-Web/statamic-addon-template`. It starts with the template's copy of the synced files, which gets no updates until the repository is added to the sync in `UAMS-Web/uams-claude-skills`. It has no `LICENSE`, and `composer.json` has no `license` field.

**Why.** The template is itself a sync target (`UAMS-Web/uams-claude-skills#466`), so "Use this template" copies what its last sync left, and the first sync of the new repository brings those copies up to date. The license waits on the general decision from UAMS legal in `UAMS-Web/uams-statamic#261`.

**Rejected.** Copying a license from an existing add-on: legal has not decided which license applies.

**Companion.** `UAMS-Web/uams-statamic#261`.

## 2026-12-05: A template repository skips the wiki currency check (#134)

**Decision.** `publish-wiki.yml` runs `check-wiki-current.mjs` before publishing, except where `github.event.repository.is_template` is true.

**Why.** The template's `docs/wiki/` pages are skeletons that hold placeholder text on purpose, so the check would fail every publish there. A generated repository is not a template, so its copy of the workflow runs the check with no edit. If the field were ever absent from the event, the check would run, which fails the publish and leaves the wiki as it was.

**Rejected.** A condition on the repository name: a rename of the template's name through a generated repository's files could carry the skip into it. Filling in the skeletons so that they pass: the placeholder text is what an add-on replaces. Removing the step from the template's copy: the add-ons would not inherit it.

**Companion.** `UAMS-Web/statamic-addon-template#134`.

## 2026-12-14: The `statamic/cms` floor is `^6.43.2` (#197)

**Decision.** `composer.json` requires `statamic/cms` `^6.43.2`, as every repository of the organization does.

**Why.** `uams-web/patches-statamic-cms` pins an exact 6.43 release and the version in use is 6.43 or later. Under `^6.35`, only the `Compatibility (lowest statamic/cms)` job installed the older releases, resolving to the oldest one the constraint allowed; every other job and `composer.lock` ran 6.43.

**Rejected.** Keeping `^6.35`: it promised compatibility with 6.35 through 6.42, which only the lowest-version job installed and no site of the organization runs, while the patched and deployed releases are 6.43 or later.

**Companion.** `UAMS-Web/statamic-addon-template#197`.

## 2026-12-14: Pest also runs on Windows (#201)

**Decision.** The chain's `pest` job runs on `windows-latest` as well as `ubuntu-latest` (`windows-jobs: pest`). No job runs on macOS, and every other job stays on Linux. Add-ons already generated from the template keep their own workflow.

**Why.** Two failures of parallel Pest workers happen only on Windows (`UAMS-Web/aether-logo-list#89`, `UAMS-Web/aether-multisite-forms#126`), and Ubuntu cannot reproduce either.

**Rejected.** Linux only, which leaves both guards untested where they matter. Windows and macOS legs: no failure that only macOS shows is on record.

**Companion.** `UAMS-Web/statamic-addon-template#201`.

## 2026-12-23: The Bynder integration is its own add-on, `aether-bynder` (UAMS-Web/aether-bynder#1)

**Decision.** This repository is the home of the Bynder integration: a Control Panel browser for a Bynder asset library, and the import of the chosen assets, their metadata and their credits into Statamic. It started from `UAMS-Web/statamic-addon-template` at `1c96701`, with no `LICENSE` yet. The template's entries above are kept, as the template README's step 5 allows.

**Why.** The `statamic-addon-lifecycle` skill starts every add-on from the template and records the revision it started from; the feature tickets filed in this repository build on that start.

**Rejected.** None recorded: the repository was created as one of the new add-ons, and no other home was weighed on this ticket.

**Companion.** `UAMS-Web/aether-bynder#1`.

## 2026-12-23: The add-on is MIT licensed, ahead of UAMS legal's decision

**Decision.** `aether-bynder` is MIT licensed: a `LICENSE` file with the MIT text, copyright 2026 UAMS Web Services (the `authors` entry in `composer.json`), and `"license": "MIT"` in `composer.json`. The README's License section names it and links the file, and `tests/Unit/ReadmeTest.php` and `tests/Unit/SubmissionReadinessTest.php` pin both.

**Why.** Josh ruled on 2026-12-23 that the Aether add-ons are MIT licensed, and a public package needs a declared license. The file can change if UAMS legal decides otherwise in `UAMS-Web/uams-statamic#261`, which no longer gates this.

**Rejected.** Waiting for UAMS legal before declaring a license.

**Companion.** `UAMS-Web/aether-bynder#20`.

## 2026-12-24: A wait before a retry is bounded at 30 seconds in a web request (UAMS-Web/aether-bynder#24)

**Decision.** In a web request no single wait before a retry exceeds 30 seconds: a doubling wait is cut to 30 seconds, and a `Retry-After` longer than that raises `RateLimited` (HTTP 429) or `ServerUnavailable` (a transient answer) at once. A console command or a queue worker, such as the scheduled sync in #12, waits as long as Bynder asks. `Api\WaitLimit` carries the bound, bound by the service provider from `runningInConsole()`.

**Why.** Bynder documents a five-minute pause for a client over its limit, and the client waited with `Sleep` inside the request, so a long `Retry-After` would hold a Control Panel request open past a web server's timeout. A queued run has no such timeout and should finish once the limit clears.

**Rejected.** One 30-second cap everywhere: the sync would give up on limits Bynder clears in minutes. No cap: a web request could hang for minutes past the timeout.

**Residual.** 30 seconds is the ticket's example, not a measured limit, and whether Bynder sends `Retry-After` on a 429 at all is not verified; only the 429 status is documented.

## 2026-12-24: An import downloads only from public addresses, with no host list (UAMS-Web/aether-bynder#36)

**Decision.** An import's download, and each of up to five redirects it follows, is checked by where its host resolves, not by its name: the host is looked up (IPv4), the download is refused with `ImportFailed` when any address is loopback, private, link-local, shared or otherwise reserved (PHP's `FILTER_FLAG_GLOBAL_RANGE`, plus the NAT64 prefixes it counts as global), when the host does not resolve, or when the location is not HTTP or HTTPS with an ASCII host (cURL would look up a non-ASCII host under its punycode name, not the name checked), and the request is pinned with `CURLOPT_RESOLVE` to the address that was checked. Redirects are followed by the importer, one at a time, rather than by Guzzle. There is no host list and no new setting.

**Why.** The risk is a portal answer that makes the server fetch from its own network and publish the response as an asset. Refusing non-public addresses closes it without knowing Bynder's delivery hosts, which change with its CDN, and pinning the checked address closes the gap between the check and the connection (DNS rebinding).

**Rejected.** An allowlist of host names (the portal plus measured Bynder and S3 hosts): it needs a real-portal measurement first and breaks when Bynder changes CDN. Both together: the allowlist's costs for no gain over the address check against the stated risk.

**Residual.** A Bynder host that resolved to an address that looks private, or only to IPv6, would be refused, naming the host. The pin holds only where cURL connects directly: a proxy from the environment (`HTTPS_PROXY`, or `HTTP_PROXY` in the console) looks the host up itself, and without `ext-curl` Guzzle's stream handler ignores the pin; in both cases the address check still runs, but the gap between check and connection is open. Each of up to six requests may take the five-minute download timeout. Whether originals and derivatives from a real portal still import is checked against a real portal separately.

## 2026-12-25: A Bynder webhook is checked by a shared secret, and a sync never deletes (UAMS-Web/aether-bynder#12)

- **Decided:** the webhook accepts a notice carrying `BYNDER_WEBHOOK_SECRET` in a header or the URL's `secret` parameter, compared in constant time, and refuses every notice while the secret is unset. A sync records a withdrawn or archived Bynder asset under `bynder_sync` and keeps the Statamic asset and its file.
- **Why:** the ticket allows a signature or a shared secret; Bynder sends its webhooks through Amazon SNS, whose signature check means fetching and trusting a signing certificate from a URL the message names, which is more to get wrong than a secret the site sets on the subscription URL. Deleting a withdrawn asset would break every entry that uses it without an editor seeing why.
- **Rejected:** verifying the SNS signature (more moving parts, and a fetch to a URL taken from the request); following an SNS subscription confirmation automatically (the add-on would fetch a URL from an unauthenticated part of the body).
- **Residual:** the notice shape is read from Bynder's SNS documentation, not from a real portal; a notice naming the asset under another key answers HTTP 422 until the key is added.

## 2026-12-25: Alt text and credit get their own rules and a review flag (UAMS-Web/aether-bynder#9)

- **Decided:** `alt` and `credit` are rules beside `mapping`, each a `field`, a `source` taken as finished and a `fallback` flagged for review. A field neither fills is left empty and flagged. The flag is a list under `bynder_review` in the asset's data, mirrored to an optional toggle named by `review_field`, and it clears when the asset is saved with other text in the field. The **Bynder** utility lists the flagged assets.
- **Why:** the ticket asks for a flag on an existing blueprint field where there is one and a stored flag otherwise; keeping the stored list always, and mirroring it, gives the listing one place to read whatever the blueprint holds. "Fallback" is read as the source a site chose as second best, so it is named in the rule rather than inferred from which source filled the field.
- **Rejected:** flagging only from `mapping` entries (no way to say which source was the fallback); a separate review store outside the asset (a second record to keep in step with the asset's own data).
- **Defaults:** alt text has no source and falls back to the description, so every import is flagged until a portal names an alt-text metaproperty; credit comes from the copyright field with no fallback.

## 2026-12-25: Imported files are copied, never referenced live (UAMS-Web/aether-bynder#11)

- **Decided:** every imported file is copied into a Statamic asset container and served by the site. Storing only a Bynder id and URL, and serving the file from Bynder's delivery network, is not supported, for the whole site or for a field.
- **Why:** a copied file keeps Glide manipulation, caching, focal points and the site's own delivery, and pages do not depend on Bynder's availability. It matches what the add-on already does: the import downloads the file, and a sync never deletes a copy.
- **Rejected:** reference only (Statamic could not manipulate or cache the file, and a withdrawn asset would break every page using it); a per-field choice (the most code and two behaviors to test, with no field yet needing a live reference).
- **Residual:** ending usage rights in Bynder does not take a copy off the site; a sync records the withdrawal and an editor removes the asset. A reference mode is filed as a new ticket only if a real field needs one. The comparison is the wiki page `Copying-or-referencing-assets.md`.
