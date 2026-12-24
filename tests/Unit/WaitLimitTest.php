<?php

declare(strict_types=1);

use UAMSWeb\Aether\Bynder\Api\WaitLimit;

/**
 * The longest single wait before a retry: 30 seconds in a web request, none
 * in a console or queued run (UAMS-Web/aether-bynder#24).
 *
 * @command  vendor/bin/pest tests/Unit/WaitLimitTest.php
 */
it('limits a web request to 30 seconds and leaves a console run unlimited', function (): void {
    // Read the limit for each kind of process
    $web = WaitLimit::forProcess(runningInConsole: false);
    $console = WaitLimit::forProcess(runningInConsole: true);

    // Expect 30 seconds for the web request and none for the console
    expect(WaitLimit::WEB_REQUEST_SECONDS)->toBe(30)
        ->and($web->seconds)->toBe(30)
        ->and($console->seconds)->toBeNull();
});

it('cuts a wait longer than the limit to the limit', function (int $milliseconds, int $capped): void {
    // Cut the wait to the web request's limit
    $limit = WaitLimit::webRequest();

    // Expect the limit itself kept and a millisecond more cut
    expect($limit->cap($milliseconds))->toBe($capped);
})->with([
    'no wait' => [0, 0],
    'under the limit' => [29_999, 29_999],
    'exactly the limit' => [30_000, 30_000],
    'a millisecond over' => [30_001, 30_000],
    "Bynder's five-minute pause" => [300_000, 30_000],
]);

it('never limits a wait when there is no limit', function (): void {
    // Measure a long wait with no limit
    $limit = WaitLimit::none();

    // Expect it allowed and unchanged
    expect($limit->seconds)->toBeNull()
        ->and($limit->cap(300_000))->toBe(300_000);
});
