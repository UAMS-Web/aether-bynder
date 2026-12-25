<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

/**
 * Looks up the addresses a host name resolves to, so an import can check
 * where a download would connect before it connects
 * (UAMS-Web/aether-bynder#36).
 */
interface HostResolver
{
    /**
     * The addresses a host name resolves to.
     *
     * @param  string  $host  The host name, not an IP address.
     * @return list<string> The addresses, or none when the name does not resolve.
     */
    public function addresses(string $host): array;
}
