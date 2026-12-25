<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Tests\Fixtures;

use UAMSWeb\Aether\Bynder\Import\HostResolver;

/**
 * Resolves host names from a fixed map, so a test controls where a download
 * would connect without a DNS lookup.
 */
final class FixedHostResolver implements HostResolver
{
    /**
     * The hosts looked up so far, in order.
     *
     * @var list<string>
     */
    public array $asked = [];

    /**
     * @param  array<string, array<string>>  $hosts  The addresses of each host, in order; a host not in it resolves to `$fallback`.
     * @param  list<string>  $fallback  The addresses of any other host: a public one by default.
     */
    public function __construct(
        private readonly array $hosts = [],
        private readonly array $fallback = ['151.101.1.1'],
    ) {}

    /**
     * The addresses the map gives a host.
     *
     * @param  string  $host  The host name.
     * @return list<string> The addresses.
     */
    public function addresses(string $host): array
    {
        $this->asked[] = $host;

        return array_values($this->hosts[$host] ?? $this->fallback);
    }
}
