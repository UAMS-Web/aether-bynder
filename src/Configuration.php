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
        // Count only a string with something other than whitespace in it
        $value = $this->settings[$key] ?? null;

        return is_string($value) && trim($value) !== '';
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
