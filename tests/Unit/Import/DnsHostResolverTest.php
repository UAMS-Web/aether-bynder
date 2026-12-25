<?php

declare(strict_types=1);

use UAMSWeb\Aether\Bynder\Import\DnsHostResolver;

/**
 * The system resolver answers a host's IPv4 addresses, and none for a name
 * that does not resolve (UAMS-Web/aether-bynder#36). `localhost` resolves
 * from the hosts file, and `.invalid` never resolves (RFC 2606).
 *
 * @command  vendor/bin/pest tests/Unit/Import/DnsHostResolverTest.php
 */
it('answers the IPv4 addresses a host resolves to', function (): void {
    expect(new DnsHostResolver()->addresses('localhost'))->toContain('127.0.0.1');
});

it('answers no address for a name that does not resolve', function (): void {
    expect(new DnsHostResolver()->addresses('aether-bynder.invalid'))->toBe([]);
});
