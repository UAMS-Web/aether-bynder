# Statamic add-on template

The starting point for new UAMS Statamic add-ons. It is a GitHub template repository: generate a new repository from it, then follow the steps below. It was extracted from [`UAMS-Web/aether-multisite-forms`](https://github.com/UAMS-Web/aether-multisite-forms) and holds only the generic parts, with none of that add-on's code or documentation.

## What is in it

- `composer.json` with a placeholder name and namespace, and a `src/ServiceProvider.php` stub.
- A Pest and Orchestra Testbench scaffold: `tests/Unit` boots nothing, `tests/Integration` boots a minimal Statamic through `tests/TestCase.php`.
- Tool configuration: `phpunit.xml`, `pint.json`, `rector.php` and `rector-sweep.php`, `phpstan.neon.dist`, `vite.config.js` and `vitest.config.js`. The committed `resources/dist` is the build of two empty Control Panel entry files.
- The generic guards in `scripts/`, with their tests, and `patches.json`, which applies patches from the `uams-web/patches-*` packages.
- `.github/`: workflows, the setup action, issue and pull request templates, and Dependabot.
- `.githooks/pre-commit`, wired by `composer install`.
- `docs/DECISIONS.md`, the decision log, with the log's rules.
- A wiki skeleton in `docs/wiki/` (Home, sidebar, footer, and one skeleton page per page shape), and the `publish-wiki.yml` workflow that publishes it on each release.
- `AGENTS.md`, the agent instructions.
- A copy of the synced files (the rules and skills in `.agents/`, `.claude/` and `.cursor/`, `.claude/sync-manifest.jsonc`, `.github/workflows/synced-checks.yml`, and the generated section of `AGENTS.md`; also the parts of `CONTRIBUTING.md`, `.claude/settings.json`, `.github/` and the root spell-check files that the sync writes), as the template's last sync left them. The `github-wiki` and `marketplace-review` skills are among them. See [Onboard to the sync](#3-onboard-to-the-sync).
- `docs/DEVELOPMENT.md` (developing against a host), `docs/SUBMISSION.md` (the Packagist and Marketplace checklist), a placeholder `config/statamic-addon-template.php`, and the tests that pin the README and `composer.json` (`tests/Unit/ReadmeTest.php`, `tests/Unit/SubmissionReadinessTest.php`) and a host-bound smoke test (`tests/Feature/HostRegistersAddonTest.php`).

## What is deliberately left out

- **`LICENSE`**, and the `license` field in `composer.json`. The choice waits on the general decision from UAMS legal in [`UAMS-Web/uams-statamic#261`](https://github.com/UAMS-Web/uams-statamic/issues/261).
- `docs/SPEC.md`, the add-on's wiki pages and the add-on's own code.

## Requirements

The template targets PHP 8.4 or later and Statamic 6.43.2 or later, matching `composer.json`. An add-on's own README states its floors the same way, and `tests/Unit/ReadmeTest.php` fails when they drift from `composer.json`.

Developing against a host application is covered in [the development guide](docs/DEVELOPMENT.md), and the Packagist and Marketplace steps in [the submission checklist](docs/SUBMISSION.md).

## Starting an add-on

### 1. Generate and rename

1. Use **Use this template** on GitHub to create the new repository.
2. Enable Actions before the first pull request. Open the new repository's **Actions** tab, and where it shows a banner with a button to enable Actions, click it. Until then a repository generated from the template starts no `pull_request` or `push` workflow runs: on `UAMS-Web/aether-schema#6`, its first pull request, only CodeQL ran, and `CI` and `Synced checks` ran only when dispatched by hand. It worked when the Actions tab shows no such banner and the first pull request runs the `CI`, `Synced checks` and `Pull-request body checks` workflows beside CodeQL. A pull request that runs only CodeQL means Actions is still off. Do not rely on the `actions/permissions` endpoint to tell: it has been read only after the banner was dealt with, where it reported `enabled: true`, so whether it reports the off state is not known.
3. Replace every placeholder. This lists them, leaving out the synced rules and skills, which are never edited in an add-on:

   ```bash
   grep -rniE "addon[-_ ]?template" --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git --exclude-dir=.claude --exclude-dir=.agents --exclude-dir=.cursor --exclude=package-lock.json --exclude=composer.lock .
   ```

   - `composer.json`: `name`, `description`, `keywords`, `homepage`, `support`, the two `psr-4` namespaces, `extra.statamic` and `extra.laravel.providers`. Set `extra.statamic.name` to the add-on's own display name: the template's `Statamic Addon Template` is the template's name, and an add-on does not keep it.
   - `package.json`: `name`, and the two `name` fields near the top of `package-lock.json`, which the command above leaves out.
   - The `UAMSWeb\AddonTemplate` namespace in `src/` and `tests/`. Make it `UAMSWeb\Aether\<Product>`, or `UAMSWeb\Aether\<Family>\<Product>` where a family groups packages: every add-on in the Aether ecosystem sits under `UAMSWeb\Aether\`. The level stays `UAMSWeb\<Product>` only for an add-on outside that ecosystem, and the family level is optional there too. The `autoload.psr-4` key maps that whole prefix to `src/` ([PSR-4](https://www.php-fig.org/psr/psr-4/) allows a prefix of any depth), so the files under `src/` do not move when the prefix changes. A prefix has one owner or none, and two packages never map the same one. Neither `UAMSWeb\Aether\` nor a family level that no package owns is mapped by anyone: `UAMSWeb\Aether\Forms\Settings\` and `UAMSWeb\Aether\Forms\Multisite\` are two packages' keys, and no package maps `UAMSWeb\Aether\Forms\`. A package may instead own its prefix with a companion nested inside it: one package maps `UAMSWeb\Aether\People\` and another maps `UAMSWeb\Aether\People\ListingsManagement\`. Composer picks the longest matching prefix, so a nested prefix works only when the outer package has no directory under `src/` named after the inner one (here, no `src/ListingsManagement/` in the `UAMSWeb\Aether\People\` package).
   - `tests/Integration/ServiceProviderTest.php`: the package name.
   - `config/statamic-addon-template.php`: rename it to the add-on's handle (the package name without its vendor), and the tag in `tests/Integration/ServiceProviderTest.php` and `docs/DEVELOPMENT.md`. Delete it and its test if the add-on has no settings.
   - `AGENTS.md`: the title and the "About this repository" paragraph.
   - `CONTRIBUTING.md`: the title.
   - `.github/ISSUE_TEMPLATE/config.yml`: leave the security link, which the first sync rewrites.
   - `docs/DEVELOPMENT.md` and `docs/SUBMISSION.md`: the package name, and the host's name.
   - `tests/Feature/HostRegistersAddonTest.php`: the namespace and package name.
   - `docs/wiki/`: every page, and the repository name and version in `_Footer.md`, `_Sidebar.md` and `Home.md`.
   - `.github/workflows/ci.yml`: keep the `RUN_REMOTE_CI` gate on every job: a generated add-on is public, where it does nothing while the variable is unset, and `scripts/remote-ci-gate.test.mjs` fails if a job lacks it.
4. Replace this README with the add-on's own. It has to state `PHP 8.4 or later` and `Statamic 6.43.2 or later` (the floors in `composer.json`), show `composer require uams-web/statamic-addon-template` with the add-on's package name, and link `docs/DEVELOPMENT.md` and `docs/SUBMISSION.md`; `tests/Unit/ReadmeTest.php` checks all of it. Once the add-on has a license, the README names it and links `LICENSE`.
5. Replace the seed entry in `docs/DECISIONS.md` with the add-on's own first decision, or keep it and add yours after it. The decision-log guard needs at least one entry.
6. Run `composer install`, which installs the dependencies, applies the patches in `patches.json` and sets `core.hooksPath` to `.githooks`. Then run `composer update --lock` if `composer.lock` needs to follow the new name.
7. Run `npm ci` after `composer install` (`@statamic/cms` is a `file:` link into `vendor/`), then `composer ci` and `npm run test:scripts`.
8. Apply the repository settings and its ruleset with the command in [Apply the repository settings](#4-apply-the-repository-settings), and do the steps it leaves for a person (the wiki's first page among them) from [What the command leaves for a person](#5-what-the-command-leaves-for-a-person).

### 2. Add the add-on

Write the add-on under `src/`, with tests under `tests/Unit` and `tests/Integration`. Control Panel assets go in `resources/js` and `resources/css`; run `npm run build` and commit `resources/dist`, because a Composer install does not run npm. Delete the Vite files, the `built-assets` job and `tests/Unit/ViteBuildTest.php` together if the add-on has no Control Panel assets.

The `checks` call in `ci.yml` passes `mutate: false`. The template's `src/` holds no code a mutator changes, so the chain's mutation pass would create no mutants and fail on a push to `main`. It also passes `mutate-ignore: true`, so the chain's `mutate-ignore` job still checks the `@pest-mutate-ignore` annotations while the mutation pass is off. Once the add-on has code, delete both inputs: the chain's `mutate-ignore` job runs whenever `mutate` is on, and the chain's `mutate` job then runs `composer mutate` on the classes a pull request changes (and passes, saying why, when it changes none) and on everything `composer mutate` covers for a push. The `@pest-mutate-ignore` line on `ServiceProvider`'s `$vite` property can go once a test covers those lines or the property is gone; remove its entry in `tests/mutate-ignore-breadth.baseline.json` in the same change, or `check-mutate-ignore-breadth` fails on it.

### 3. Onboard to the sync

Add the repository to `shared/manifest.json` in `UAMS-Web/uams-claude-skills`, with the profiles `core`, `php`, `pest`, `laravel`, `laravel-package`, `statamic`, `statamic-package`, `tests` and `quality`, following that repository's `shared/README.md` ("Adding a repository"). Once the manifest change has merged and the sync has been run for the add-on, it opens a pull request that brings the copies the add-on started with up to date. A public add-on is skipped until its entry has `publicReviewed: true`. The synced copies are never edited in the add-on, before that pull request or after it.

There is nothing to restore by hand afterwards. The sync delivers `.github/workflows/synced-checks.yml`, which carries the `Registered patches (every declared patch is recorded)` job. The synced-files and mutation-instrument checks are not in that file: the shared chain that `ci.yml` calls runs them. The synced-files check reports as `checks / Synced files (no hand-edited rules or skills) (<operating system>)`. The mutation-instrument check runs in the chain's mutation job, before a mutation run, so a caller passing `mutate: false`, as this template does, skips it. Do not copy any of these checks into `ci.yml` as a job of its own: the sync or the chain already places each one, and two jobs under one name report one check. A `composer test:mutation-instrument` script is optional: define one only to scope the probe to the suites the add-on's own mutation run uses, and the mutation job then runs it in place of the delivered script.

### 4. Apply the repository settings

From the new repository's root, with `gh` signed in as someone who administers it, run the command in plan mode first:

```bash
node .claude/skills/repository-settings/scripts/apply-addon-settings.mjs UAMS-Web/<repo>
```

It only reads: it prints each setting and ruleset change it would make and writes nothing. Run it again with `--apply` to make them:

```bash
node .claude/skills/repository-settings/scripts/apply-addon-settings.mjs UAMS-Web/<repo> --apply
```

`--apply` asks "Apply N changes? [y/N]" before the first write, and reads every change back afterwards. The command is delivered by the sync (the `repository-settings` skill), so run this step after [Onboard to the sync](#3-onboard-to-the-sync) has merged. What it sets, and why, is in that skill; this README does not list it.

### 5. What the command leaves for a person

- **Add the repository to the sync's manifest and dispatch the sync**, as in [Onboard to the sync](#3-onboard-to-the-sync).
- **Create the wiki's first page, before the add-on's first release.** In the new repository, open the Wiki tab, choose *Create the first page* and save it. A repository generated from the template does not get a wiki, and the wiki's git repository does not exist until a first page does, so `publish-wiki.yml` fails on its push without it. The first publish replaces that page with `docs/wiki/`. Before that release, fill in or delete every skeleton page and give each page that stays a `Written against` line: the publish run fails while a page holds template text or is behind the release. Also restrict wiki editing to collaborators (*Settings*, *Features*), since a publish overwrites browser edits. The `github-wiki` skill has the detail. Delete `publish-wiki.yml` and `docs/wiki/` if the add-on will have no wiki.
- **Tags, releases and Packagist**, per [the submission checklist](docs/SUBMISSION.md).
- A `LICENSE` and `composer.json`'s `license` field, once `UAMS-Web/uams-statamic#261` is decided.

## Keeping the tooling separable

The generic tooling is meant to move into the sync later, so it sits in plain files (`scripts/`, the configuration files, `.github/`) with nothing in them specific to an add-on. Keep it that way: add-on logic goes in `src/` and `tests/`, not in the tooling.
