<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

/**
 * Resolves a host name to its IPv4 addresses through the system resolver.
 *
 * Only IPv4 addresses are looked up, so a download is pinned to one of them
 * and a host that has only IPv6 addresses does not resolve.
 */
final readonly class DnsHostResolver implements HostResolver
{
    /**
     * The IPv4 addresses a host name resolves to.
     *
     * @param  string  $host  The host name, not an IP address.
     * @return list<string> The addresses, or none when the name does not resolve.
     */
    public function addresses(string $host): array
    {
        // `gethostbynamel` answers false for a name that does not resolve
        $addresses = gethostbynamel($host);

        return $addresses === false ? [] : $addresses;
    }
}
