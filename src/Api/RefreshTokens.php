<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use UAMSWeb\Aether\Bynder\Configuration;

/**
 * The refresh token of a completed authorization-code sign-in
 * (UAMS-Web/aether-bynder#23), kept encrypted with the application key in the
 * cache store, per portal and client, with no expiry.
 *
 * A cleared cache or a changed application key loses it, and a person signs
 * in again from the Bynder utility.
 */
final readonly class RefreshTokens
{
    /**
     * @param  Cache  $cache  The cache store that holds the token.
     * @param  Configuration  $configuration  The portal and client the token belongs to.
     */
    public function __construct(private Cache $cache, private Configuration $configuration) {}

    /**
     * The stored refresh token.
     *
     * @return ?string The token, or null when none is stored or it cannot be decrypted.
     */
    public function get(): ?string
    {
        // Read the encrypted token, if any
        $stored = $this->cache->get($this->key());
        if (! is_string($stored)) {
            // Without this return the facade coerces the value for `decryptString`, which throws
            // `DecryptException`, so `get` still returns null; the return only skips that
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        // Decrypt it; one the key cannot open, an empty one included, is dropped, so the utility asks for a new sign-in
        try {
            $token = Crypt::decryptString($stored);
        } catch (DecryptException) {
            $this->forget();

            return null;
        }

        return $token === '' ? null : $token;
    }

    /**
     * Whether a refresh token is stored.
     *
     * @return bool True when one is stored and can be decrypted.
     */
    public function has(): bool
    {
        return $this->get() !== null;
    }

    /**
     * Store a refresh token, encrypted, in place of any earlier one.
     *
     * @param  string  $token  The refresh token.
     */
    public function put(string $token): void
    {
        $this->cache->forever($this->key(), Crypt::encryptString($token));
    }

    /**
     * Drop the stored refresh token.
     */
    public function forget(): void
    {
        $this->cache->forget($this->key());
    }

    /**
     * The cache key, per portal and client.
     *
     * @return string The key.
     */
    private function key(): string
    {
        return 'aether-bynder.refresh-token.'.hash('sha256', $this->configuration->baseUrl()."\n".$this->configuration->value('client_id'));
    }
}
