<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Statamic\Addons\Manifest;
use Statamic\Facades\Search;
use Statamic\Search\Comb\Index;
use UAMSWeb\Aether\Bynder\Tests\TestCase;

/**
 * What the Integration suite's base class and configuration do to keep tests
 * apart.
 *
 * @command  vendor/bin/pest tests/Integration/TestCaseTest.php --parallel --processes=4
 */
it('names an add-on manifest per parallel worker', function (): void {
    // A worker token names its own file, and no token leaves Statamic's path alone
    expect(TestCase::addonsCachePath('2'))->toBe('bootstrap/cache/test_2_addons.php')
        ->and(TestCase::addonsCachePath(3))->toBe('bootstrap/cache/test_3_addons.php')
        ->and(TestCase::addonsCachePath(null))->toBeNull();
});

it("boots Statamic on this worker's own add-on manifest", function (): void {
    // Boot again from a clean variable, as the first test in a worker does
    unset($_SERVER['STATAMIC_ADDONS_CACHE']);
    $this->refreshApplication();

    // In a parallel run the worker's own file, and Statamic's usual one in a serial run
    $expected = TestCase::addonsCachePath($_SERVER['TEST_TOKEN'] ?? null) ?? 'bootstrap/cache/addons.php';

    expect(app(Manifest::class)->manifestPath)->toBe(app()->basePath($expected));
});

it('names a search index directory per parallel worker', function (): void {
    // A worker token names its own directory, and no token leaves Statamic's path alone
    expect(TestCase::searchIndexPath('2'))->toBe(storage_path('statamic/search-2'))
        ->and(TestCase::searchIndexPath(3))->toBe(storage_path('statamic/search-3'))
        ->and(TestCase::searchIndexPath(null))->toBeNull()
        ->and(TestCase::searchIndexPath(2.5))->toBeNull();
});

it("writes the search indexes to this worker's own directory", function (): void {
    // In a parallel run the worker's own directory, and Statamic's usual one in a serial run
    $expected = TestCase::searchIndexPath($_SERVER['TEST_TOKEN'] ?? null) ?? storage_path('statamic/search');

    $index = Search::index('default');
    expect($index instanceof Index ? $index->path() : null)->toBe($expected.'/default.json');
});

it('logs no deprecation, so a test that reads the log sees only its own lines', function (): void {
    // Collect the log
    $log = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$log): void {
        $log[] = $event->level.' '.$event->message;
    });

    // Raise a deprecation, as a dependency does under a newer PHP
    trigger_error('A deprecated call in a dependency.', E_USER_DEPRECATED);

    // Expect nothing logged
    expect($log)->toBe([]);
});
