<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder;

/**
 * The add-on's Bynder settings, as read from `config('aether-bynder')`.
 *
 * The connection is configured when the portal domain is set and either a
 * permanent token or both halves of the OAuth client are set. The default
 * asset container is reported but is not needed for the connection. A value
 * that is not a string, or is blank, counts as not set.
 *
 * Without a permanent token the OAuth client signs in with its client
 * credentials, unless `grant` is `authorization_code`: a person then signs in
 * to Bynder from the Bynder utility (UAMS-Web/aether-bynder#23).
 */
final readonly class Configuration
{
    /**
     * The environment variable each setting is read from, keyed by setting.
     *
     * @var array<string, string>
     */
    public const array VARIABLES = [
        'domain' => 'BYNDER_DOMAIN',
        'client_id' => 'BYNDER_CLIENT_ID',
        'client_secret' => 'BYNDER_CLIENT_SECRET',
        'permanent_token' => 'BYNDER_PERMANENT_TOKEN',
        'container' => 'BYNDER_CONTAINER',
        'folder' => 'BYNDER_FOLDER',
        'derivative' => 'BYNDER_DERIVATIVE',
        'webhook_secret' => 'BYNDER_WEBHOOK_SECRET',
    ];

    /**
     * @param  array<array-key, mixed>  $settings  The add-on's config array.
     */
    public function __construct(private array $settings) {}

    /**
     * Read the settings from the application's config.
     *
     * @return self The settings as they stand now.
     */
    public static function fromConfig(): self
    {
        // Read the add-on's config, treating an absent one as empty
        $settings = config('aether-bynder');

        return new self(is_array($settings) ? $settings : []);
    }

    /**
     * Whether a setting holds a non-blank string.
     *
     * @param  string  $key  The setting, one of the keys of `VARIABLES`.
     * @return bool True when the setting is set.
     */
    public function has(string $key): bool
    {
        return $this->value($key) !== null;
    }

    /**
     * The environment variables the connection still needs, in `VARIABLES` order.
     *
     * @return list<string> The missing variables, empty when configured.
     */
    public function missing(): array
    {
        // The domain is always needed
        $needed = ['domain'];

        // Without a permanent token, both halves of the OAuth client are needed
        if (! $this->has('permanent_token')) {
            $needed[] = 'client_id';
            $needed[] = 'client_secret';
        }

        // Keep the variables of the needed settings that are not set
        $missing = [];
        foreach ($needed as $key) {
            if (! $this->has($key)) {
                $missing[] = self::VARIABLES[$key];
            }
        }

        return $missing;
    }

    /**
     * Whether the connection has every setting it needs.
     *
     * @return bool True when nothing is missing.
     */
    public function isConfigured(): bool
    {
        return $this->missing() === [];
    }

    /**
     * Fail with a message naming the missing variables, before any request is made.
     *
     * @throws MissingConfiguration When the connection is not configured.
     */
    public function assertConfigured(): void
    {
        // Nothing to report when every needed setting is present
        $missing = $this->missing();
        if ($missing === []) {
            return;
        }

        // Mention the permanent token only when the OAuth client is what is missing
        $clientMissing = array_intersect($missing, [self::VARIABLES['client_id'], self::VARIABLES['client_secret']]) !== [];

        throw MissingConfiguration::forVariables($missing, $clientMissing);
    }

    /**
     * A setting's value with surrounding whitespace removed, or null when it is not set.
     *
     * @param  string  $key  The setting, one of the keys of `VARIABLES`.
     * @return ?string The trimmed value, or null.
     */
    public function value(string $key): ?string
    {
        // Count only a string with something other than whitespace in it
        $value = $this->settings[$key] ?? null;
        $trimmed = is_string($value) ? trim($value) : '';

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Whether the connection authenticates with a permanent token rather than the OAuth client.
     *
     * @return bool True when a permanent token is set.
     */
    public function usesPermanentToken(): bool
    {
        return $this->has('permanent_token');
    }

    /**
     * Whether the OAuth client signs in with the authorization code a person
     * grants in the browser, rather than with its client credentials.
     *
     * @return bool True when no permanent token is set and `grant` is `authorization_code`, in any case.
     */
    public function usesAuthorizationCode(): bool
    {
        $grant = $this->value('grant');

        return $grant !== null && ! $this->usesPermanentToken() && strtolower($grant) === 'authorization_code';
    }

    /**
     * The portal's base URL, built from the domain over HTTPS.
     *
     * A scheme or trailing slashes given with the domain are dropped, so
     * `https://example.bynder.com/` and `example.bynder.com` give the same URL.
     *
     * @return string The base URL, such as `https://example.bynder.com`.
     */
    public function baseUrl(): string
    {
        // Strip a scheme and any trailing slashes from the domain
        $domain = $this->value('domain') ?? '';
        if (preg_match('#^https?://#i', $domain, $scheme) === 1) {
            $domain = substr($domain, strlen($scheme[0]));
        }

        return 'https://'.rtrim($domain, '/');
    }

    /**
     * How many times a rate-limited or transient request is retried.
     *
     * @return int A whole number, 0 or more; 3 when the setting is not one.
     */
    public function retries(): int
    {
        return $this->wholeNumber('retries', 3);
    }

    /**
     * The first wait before a retry, in milliseconds.
     *
     * @return int A whole number, 0 or more; 1000 when the setting is not one.
     */
    public function backoffMs(): int
    {
        return $this->wholeNumber('backoff_ms', 1000);
    }

    /**
     * Read a setting as a whole number of 0 or more.
     *
     * @param  string  $key  The setting.
     * @param  int  $default  The number used when the setting is absent or not a whole number.
     * @return int The setting's number, or the default.
     */
    private function wholeNumber(string $key, int $default): int
    {
        // Accept an integer, or a string of digits as an environment variable gives
        $value = $this->settings[$key] ?? null;
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * Whether each setting is set, for display. Holds no setting's value.
     *
     * @return list<array{variable: string, set: bool}> One row per setting, in `VARIABLES` order.
     */
    public function statuses(): array
    {
        // Pair each variable with whether its setting is set
        $rows = [];
        foreach (self::VARIABLES as $key => $variable) {
            $rows[] = ['variable' => $variable, 'set' => $this->has($key)];
        }

        return $rows;
    }
}
