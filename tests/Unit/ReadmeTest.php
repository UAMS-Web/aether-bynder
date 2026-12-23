<?php

declare(strict_types=1);

/**
 * The README's stated requirements and license must follow `composer.json`,
 * which is what a Packagist or Marketplace visitor and Composer itself read.
 *
 * The add-on's README replaces the template's, and this test is what tells the
 * author what that README has to state.
 *
 * @command  vendor/bin/pest tests/Unit/ReadmeTest.php
 */

/**
 * The parsed `composer.json`.
 *
 * @return array{name: string, license?: string, require: array<string, string>} The manifest's name, license and requirements.
 */
function readmeComposerManifest(): array
{
    /** @var array{name: string, license?: string, require: array<string, string>} */
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The README's text.
 *
 * @return string The full contents of `README.md`.
 */
function readmeText(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/README.md');
}

it('states the PHP floor that composer.json requires', function (): void {
    // Strip the constraint operators from the required PHP version
    $floor = ltrim(readmeComposerManifest()['require']['php'], '^>=~ ');

    // Expect the README to state that floor
    expect(readmeText())->toContain('PHP '.$floor.' or later');
});

it('states the statamic/cms floor that composer.json requires', function (): void {
    // Strip the constraint operators from the required Statamic version
    $floor = ltrim(readmeComposerManifest()['require']['statamic/cms'], '^>=~ ');

    // Expect the README to state that floor
    expect(readmeText())->toContain('Statamic '.$floor.' or later');
});

it('names the license that composer.json declares, once it declares one', function (): void {
    // Read the declared license, which the template leaves out until UAMS legal decides (uams-statamic#261)
    $license = readmeComposerManifest()['license'] ?? null;

    // Expect the README to name the license and point at the file, or no license to be declared
    expect($license === null || str_contains(readmeText(), $license.'. See [`LICENSE`](LICENSE)'))->toBeTrue();
});

it('requires the package by the name composer.json gives it', function (): void {
    expect(readmeText())->toContain('composer require '.readmeComposerManifest()['name']);
});

it('states the namespace convention, with the Aether level, the PSR-4 link and the nested-prefix rules', function (): void {
    // Expect the Aether shapes and when the level is not used
    expect(readmeText())->toContain('`UAMSWeb\Aether\<Product>`')
        ->and(readmeText())->toContain('`UAMSWeb\Aether\<Family>\<Product>`')
        ->and(readmeText())->toContain('The level stays `UAMSWeb\<Product>` only for an add-on outside that ecosystem')
        // Expect the PSR-4 reference
        ->and(readmeText())->toContain('(https://www.php-fig.org/psr/psr-4/)')
        // Expect the ownership rule and the neutral family example
        ->and(readmeText())->toContain('A prefix has one owner or none')
        ->and(readmeText())->toContain('`UAMSWeb\Aether\Forms\Settings\`')
        ->and(readmeText())->toContain('`UAMSWeb\Aether\Forms\Multisite\`')
        // Expect the companion shape and the longest-prefix directory rule
        ->and(readmeText())->toContain('`UAMSWeb\Aether\People\ListingsManagement\`')
        ->and(readmeText())->toContain('has no directory under `src/` named after the inner one');
});

it('points the development guide at the README paragraph on the namespace', function (): void {
    // Expect the guide to link the README step that holds the rule
    expect((string) file_get_contents(dirname(__DIR__, 2).'/docs/DEVELOPMENT.md'))
        ->toContain('(../README.md#1-generate-and-rename)');
});

it('says the sync delivers the registered-patches job, the chain runs the synced-files and mutation-instrument checks, and no restore is needed', function (): void {
    // Expect the delivered file to be named with its one job
    expect(readmeText())->toContain('The sync delivers `.github/workflows/synced-checks.yml`, which carries the `Registered patches (every declared patch is recorded)` job.')
        // Expect both other checks to be placed in the chain, not in the delivered file
        ->and(readmeText())->toContain('The synced-files and mutation-instrument checks are not in that file: the shared chain that `ci.yml` calls runs them')
        ->and(readmeText())->toContain('`checks / Synced files (no hand-edited rules or skills) (<operating system>)`')
        // Expect the instrument check to be tied to the mutation job, which this template turns off
        ->and(readmeText())->toContain('so a caller passing `mutate: false`, as this template does, skips it')
        ->and(readmeText())->not->toContain('Mutation instrument (a mutant child can launch)')
        // Expect the old hand restore to be gone, and the warning against a second copy to stay
        ->and(readmeText())->not->toContain('restore what depends on them')
        ->and(readmeText())->not->toContain('Add each restored job')
        ->and(readmeText())->toContain('Do not copy any of these checks into `ci.yml` as a job of its own');
});

it('carries none of the three checks as a job of its own in ci.yml', function (): void {
    // Read the template's own workflow
    $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml');

    // Expect no job under the delivered names, and no step running the delivered scripts
    expect($workflow)->not->toContain('Synced files (')
        ->and($workflow)->not->toContain('Mutation instrument (')
        ->and($workflow)->not->toContain('Registered patches (')
        ->and($workflow)->not->toContain('check-registered-patches.mjs')
        ->and($workflow)->not->toContain('check-synced-files.mjs')
        ->and($workflow)->not->toContain('check-mutation-instrument.php');
});

it('says the call passes mutate: false and mutate-ignore: true, and how an add-on turns the mutate job on', function (): void {
    // Read the workflow, so a change to the call there fails here
    $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml');

    // Expect the call to turn the mutation pass off and keep the annotation audit on, and the README
    // to name both inputs and what deleting them does
    expect($workflow)->toContain('mutate: false')
        ->and($workflow)->toContain('mutate-ignore: true')
        ->and(readmeText())->toContain('passes `mutate: false`')
        ->and(readmeText())->toContain('passes `mutate-ignore: true`')
        ->and(readmeText())->toContain('delete both inputs');
});

it('points the steps at apply-addon-settings.mjs, in plan mode and with --apply, and lists what it leaves', function (): void {
    // Expect the command, run in plan mode and then with --apply, which asks before it writes
    expect(readmeText())->toContain('node .claude/skills/repository-settings/scripts/apply-addon-settings.mjs UAMS-Web/<repo>')
        ->and(readmeText())->toContain('apply-addon-settings.mjs UAMS-Web/<repo> --apply')
        ->and(readmeText())->toContain('asks "Apply N changes? [y/N]" before the first write')
        // Expect the steps the command leaves for a person
        ->and(readmeText())->toContain('### 5. What the command leaves for a person')
        ->and(readmeText())->toContain("Create the wiki's first page")
        ->and(readmeText())->toContain('**Tags, releases and Packagist**')
        // Expect no hand-written ruleset step, now that the command applies it
        ->and(readmeText())->not->toContain('The organization ruleset "main: required checks" must list');
});

it('says to enable Actions before the first pull request, and how to tell that it worked', function (): void {
    // Read the generation steps, from their heading to the next one
    $steps = explode('### 2. Add the add-on', explode('### 1. Generate and rename', readmeText())[1] ?? '')[0];

    // Expect the step to sit among the generation steps, before the first pull request
    expect($steps)->toContain("Enable Actions before the first pull request. Open the new repository's **Actions** tab")
        // Expect what a missed step looks like, and the sign that it worked
        ->and($steps)->toContain('starts no `pull_request` or `push` workflow runs')
        ->and($steps)->toContain('the first pull request runs the `CI`, `Synced checks` and `Pull-request body checks` workflows beside CodeQL')
        ->and($steps)->toContain('A pull request that runs only CodeQL means Actions is still off');
});

it('points every README anchor at a heading that exists', function (): void {
    // Collect the README's headings as GitHub anchors
    preg_match_all('/^#{2,4} (.+)$/m', readmeText(), $headings);
    $anchors = array_map(
        fn (string $heading): string => trim((string) preg_replace('/[^a-z0-9 -]/', '', strtolower($heading))),
        $headings[1],
    );
    $anchors = array_map(fn (string $anchor): string => str_replace(' ', '-', $anchor), $anchors);

    // Check each in-page link
    preg_match_all('/\]\(#([a-z0-9-]+)\)/', readmeText(), $links);

    foreach ($links[1] as $link) {
        // Expect a heading to carry that anchor
        expect($anchors)->toContain($link);
    }
});

it('links the files it points readers to, and they exist', function (): void {
    // Check each file the README points readers to
    foreach (['docs/DEVELOPMENT.md', 'docs/SUBMISSION.md'] as $path) {
        // Expect a link to the file, and the file on disk
        expect(readmeText())->toContain('('.$path.')')
            ->and(dirname(__DIR__, 2).'/'.$path)->toBeFile();
    }
});
