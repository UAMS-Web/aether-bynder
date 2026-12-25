<?php

declare(strict_types=1);

/**
 * The wiki's Reference page must name every setting and environment variable
 * the config file holds, so a site owner can finish setup from it
 * (UAMS-Web/aether-bynder#13). A setting added to the config file without a
 * row or paragraph in the page fails here.
 *
 * @command  vendor/bin/pest tests/Unit/WikiReferenceTest.php
 */

/**
 * The config file's source.
 *
 * @return string The full contents of `config/aether-bynder.php`.
 */
function wikiConfigSource(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/config/aether-bynder.php');
}

/**
 * The wiki's Reference page.
 *
 * @return string The full contents of `docs/wiki/Reference.md`.
 */
function wikiReferenceText(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/docs/wiki/Reference.md');
}

it('names every setting of the config file', function (): void {
    // Read the top-level keys the config file returns
    $keys = array_keys((array) (require dirname(__DIR__, 2).'/config/aether-bynder.php'));

    // Expect each to appear in the page as code
    expect($keys)->not->toBeEmpty();
    foreach ($keys as $key) {
        expect(wikiReferenceText())->toContain('`'.$key.'`');
    }
});

it('names every environment variable the config file reads', function (): void {
    // Collect the variables the config file passes to env()
    preg_match_all("/env\\('([A-Z_]+)'/", wikiConfigSource(), $matches);
    $variables = array_values(array_unique($matches[1]));

    // Expect each to appear in the page as code
    expect($variables)->toContain('BYNDER_DOMAIN');
    foreach ($variables as $variable) {
        expect(wikiReferenceText())->toContain('`'.$variable.'`');
    }
});

it('lists the permissions an import needs', function (): void {
    expect(wikiReferenceText())
        ->toContain('## Permissions')
        ->toContain('`access bynder utility`')
        ->toContain('`upload {container} assets`');
});
