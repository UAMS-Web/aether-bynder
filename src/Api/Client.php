<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use UAMSWeb\Aether\Bynder\Api\Exceptions\AuthenticationFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\NotFound;
use UAMSWeb\Aether\Bynder\Api\Exceptions\RateLimited;
use UAMSWeb\Aether\Bynder\Api\Exceptions\ServerUnavailable;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * The one way the add-on calls the Bynder REST API.
 *
 * It authenticates with the permanent token when one is set, and otherwise
 * with an OAuth 2.0 access token, which it caches until shortly before it
 * expires: a client-credentials token, or, when `grant` is
 * `authorization_code`, one refreshed from the stored sign-in
 * (UAMS-Web/aether-bynder#23), one request at a time under a cache lock
 * (UAMS-Web/aether-bynder#31). A request refused with HTTP 401 gets one fresh token and
 * one more try. A rate-limit (HTTP 429), a transient server answer (HTTP 500,
 * 502, 503 or 504) or a failed connection is retried with a doubling wait, or
 * the wait Bynder names in `Retry-After`, up to the configured number of
 * retries. In a web request no single wait is longer than the `WaitLimit`
 * (30 seconds): a longer doubling wait is cut to it, and a longer
 * `Retry-After` raises at once, typed by the status. A rate-limit or a
 * transient answer from the token endpoint raises at once, typed the same way.
 * Every other failure raises a `BynderRequestFailed`.
 *
 * Nothing it logs or throws carries a header, a token, a secret or a query
 * string: only the API path, the HTTP status and the retry count.
 */
final readonly class Client
{
    /**
     * The HTTP statuses retried as transient.
     *
     * @var list<int>
     */
    private const array TRANSIENT = [429, 500, 502, 503, 504];

    /**
     * The OAuth 2.0 token endpoint's path on the portal.
     */
    private const string TOKEN_PATH = 'v6/authentication/oauth2/token';

    /**
     * The OAuth 2.0 authorization endpoint's path on the portal, where a person signs in.
     */
    private const string AUTHORIZE_PATH = 'v6/authentication/oauth2/auth';

    /**
     * The scopes an authorization-code sign-in asks for: a refresh token, and
     * reading assets and metaproperties.
     *
     * @var list<string>
     */
    public const array SIGN_IN_SCOPES = ['offline', 'asset:read', 'meta.assetbank:read'];

    /**
     * How long, in seconds, a request waits for another request's refresh of
     * the stored sign-in.
     */
    private const int REFRESH_LOCK_WAIT = 10;

    /**
     * How long, in seconds, a refresh holds its lock at most: longer than
     * two token requests at the HTTP client's default 30-second timeout, so
     * the lock outlasts a slow refresh, and short enough that a request that
     * dies mid-refresh leaves no lock behind for long.
     */
    private const int REFRESH_LOCK_TTL = 90;

    /**
     * How many seconds before its expiry a cached token is dropped.
     */
    private const int EXPIRY_MARGIN = 60;

    /**
     * The first page of a search, and the page asked for when none is given.
     */
    private const int FIRST_PAGE = 1;

    /**
     * The page size asked for when none is given.
     */
    private const int DEFAULT_LIMIT = 50;

    /**
     * The largest page size Bynder serves.
     */
    private const int MAX_LIMIT = 1000;

    /**
     * @param  Configuration  $configuration  The portal and credentials.
     * @param  Http  $http  Laravel's HTTP client factory.
     * @param  Cache  $cache  The cache store that holds the access token.
     * @param  WaitLimit  $waitLimit  The longest single wait before a retry.
     * @param  RefreshTokens  $refreshTokens  The stored authorization-code sign-in.
     */
    public function __construct(
        private Configuration $configuration,
        private Http $http,
        private Cache $cache,
        private WaitLimit $waitLimit,
        private RefreshTokens $refreshTokens,
    ) {}

    /**
     * The portal's sign-in page for an authorization-code sign-in.
     *
     * @param  string  $redirectUri  Where Bynder sends the person back, registered for the portal's app.
     * @param  string  $state  The value the callback must carry back.
     * @return string The URL to send the person to.
     *
     * @throws MissingConfiguration When the connection is not configured.
     */
    public function authorizationUrl(string $redirectUri, string $state): string
    {
        // Fail on missing settings before sending anyone to the portal
        $this->configuration->assertConfigured();

        return $this->configuration->baseUrl().'/'.self::AUTHORIZE_PATH.'?'.http_build_query([
            'client_id' => $this->configuration->value('client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', self::SIGN_IN_SCOPES),
            'state' => $state,
        ], arg_separator: '&', encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * Exchange the code Bynder sent back for tokens, store the refresh token
     * and cache the access token.
     *
     * @param  string  $code  The authorization code from the callback.
     * @param  string  $redirectUri  The redirect URI the sign-in was started with.
     *
     * @throws MissingConfiguration When the connection is not configured.
     * @throws BynderRequestFailed When the token endpoint cannot be reached or does not answer with both tokens.
     */
    public function completeSignIn(string $code, string $redirectUri): void
    {
        // Fail on missing settings before any request is made
        $this->configuration->assertConfigured();

        // Exchange the code, with the client's credentials; a failed connection is raised without the code
        try {
            $response = $this->tokenRequest([
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'client_id' => $this->configuration->value('client_id'),
                'client_secret' => $this->configuration->value('client_secret'),
            ]);
        } catch (ConnectionException) {
            throw ServerUnavailable::afterRetries(self::TOKEN_PATH, 0, null);
        }

        if (! $response->successful()) {
            throw AuthenticationFailed::signInRefused($response->status());
        }

        // Keep the sign-in only when both tokens came back
        $access = $response->json('access_token');
        $refresh = $response->json('refresh_token');
        if (! is_string($access) || $access === '' || ! is_string($refresh) || $refresh === '') {
            throw AuthenticationFailed::signInRefused(null);
        }

        $this->refreshTokens->put($refresh);
        $this->cacheToken($access, $response->json('expires_in'));
    }

    /**
     * Whether an authorization-code sign-in is stored for this portal and client.
     *
     * @return bool True when a refresh token is stored.
     */
    public function signedIn(): bool
    {
        return $this->refreshTokens->has();
    }

    /**
     * Search the asset library, one page at a time.
     *
     * @param  string  $keyword  Words to match in names, tags, descriptions and the like; empty for every asset.
     * @param  list<string>  $tags  Tags every result carries.
     * @param  list<string>  $types  Asset types to include, such as `image` or `video`; empty for all.
     * @param  int  $page  The page, from 1.
     * @param  int  $limit  The page size, from 1 to 1000.
     * @return MediaPage The page of assets.
     *
     * @throws MissingConfiguration When the connection is not configured.
     * @throws BynderRequestFailed When Bynder does not answer with the page.
     */
    public function searchMedia(string $keyword = '', array $tags = [], array $types = [], int $page = self::FIRST_PAGE, int $limit = self::DEFAULT_LIMIT): MediaPage
    {
        // Ask for the page, with the total count, leaving out empty filters
        $page = max(self::FIRST_PAGE, $page);
        $limit = min(self::MAX_LIMIT, max(1, $limit));
        $query = array_filter([
            'keyword' => trim($keyword),
            'tags' => implode(',', $tags),
            'type' => implode(',', $types),
        ], static fn (string $value): bool => $value !== '') + ['page' => $page, 'limit' => $limit, 'total' => 1];
        $path = 'api/v4/media/';
        $answer = $this->get($path, $query);

        // Read the items from a plain list, or from the `media` key when the total wraps them
        $items = array_is_list($answer) ? $answer : ($answer['media'] ?? null);
        if (! is_array($items)) {
            throw BynderRequestFailed::unreadable($path, 'a list of media');
        }

        // Normalize every item
        $media = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw BynderRequestFailed::unreadable($path, 'a list of media');
            }

            $media[] = Media::fromArray($item, $path);
        }

        return new MediaPage($media, $page, $limit, self::total($answer));
    }

    /**
     * Fetch one asset with its metaproperties.
     *
     * @param  string  $id  The asset id.
     * @return Media The asset.
     *
     * @throws InvalidArgumentException When the id is empty or only dots.
     * @throws MissingConfiguration When the connection is not configured.
     * @throws NotFound When Bynder has no asset with that id.
     * @throws BynderRequestFailed When Bynder does not answer with the asset.
     */
    public function media(string $id): Media
    {
        // Fetch the asset by its encoded id, with its file versions so a replaced file can be told apart
        $path = self::assetPath($id);

        return Media::fromArray($this->get($path, ['versions' => 1]), $path);
    }

    /**
     * Ask Bynder for a temporary download URL of an asset's original file.
     *
     * @param  string  $id  The asset id.
     * @return string The download URL.
     *
     * @throws InvalidArgumentException When the id is empty or only dots.
     * @throws MissingConfiguration When the connection is not configured.
     * @throws NotFound When Bynder has no asset with that id.
     * @throws BynderRequestFailed When Bynder does not answer with a URL.
     */
    public function downloadUrl(string $id): string
    {
        // Ask for the download location of the asset's encoded id
        $path = self::assetPath($id).'download/';
        $url = Read::string($this->get($path), 's3_file');
        if ($url === null) {
            throw BynderRequestFailed::unreadable($path, 'a download URL');
        }

        return $url;
    }

    /**
     * List the portal's metaproperties and their options.
     *
     * @return list<Metaproperty> The metaproperties, in the order Bynder gives them.
     *
     * @throws MissingConfiguration When the connection is not configured.
     * @throws BynderRequestFailed When Bynder does not answer with the metaproperties.
     */
    public function metaproperties(): array
    {
        // Bynder answers with the metaproperties keyed by name
        $path = 'api/v4/metaproperties/';
        $metaproperties = [];
        foreach ($this->get($path, ['options' => 1]) as $name => $data) {
            if (! is_array($data)) {
                throw BynderRequestFailed::unreadable($path, 'a list of metaproperties');
            }

            $metaproperties[] = Metaproperty::fromArray($data, (string) $name, $path);
        }

        return $metaproperties;
    }

    /**
     * Send a GET request and return its decoded answer, retrying as the class describes.
     *
     * @param  string  $path  The API path, relative to the portal.
     * @param  array<string, int|string>  $query  The query string.
     * @return array<array-key, mixed> The decoded JSON answer.
     *
     * @throws MissingConfiguration When the connection is not configured.
     * @throws BynderRequestFailed When the request does not succeed.
     */
    private function get(string $path, array $query = []): array
    {
        // Fail on missing settings before any request is made
        $this->configuration->assertConfigured();

        $retries = $this->configuration->retries();
        $attempt = 0;
        $refreshed = false;
        while (true) {
            // Send the request, treating a failed connection like a transient answer
            try {
                $token = $this->token();
                $response = $this->http->baseUrl($this->configuration->baseUrl())
                    ->withToken($token)
                    ->acceptJson()
                    ->get($path, $query);
            } catch (ConnectionException) {
                if ($attempt >= $retries) {
                    throw ServerUnavailable::afterRetries($path, $attempt, null);
                }

                $attempt++;
                $this->pause($path, null, null, $attempt, $retries);

                continue;
            }

            // Return a successful answer
            $status = $response->status();
            if ($response->successful()) {
                return $this->decode($response, $path);
            }

            // Refresh an OAuth token once when Bynder refuses it
            if ($status === 401 && ! $refreshed && ! $this->configuration->usesPermanentToken()) {
                // Drop the refused token, but not a newer one another request cached meanwhile
                if ($this->cache->get($this->tokenKey()) === $token) {
                    $this->cache->forget($this->tokenKey());
                }

                $refreshed = true;

                continue;
            }

            if ($status === 401 || $status === 403) {
                throw AuthenticationFailed::refused($path, $status, $this->credential());
            }

            if ($status === 404) {
                throw NotFound::at($path);
            }

            // Retry a rate-limit or a transient server answer until the retries are spent
            if (in_array($status, self::TRANSIENT, true)) {
                if ($attempt >= $retries) {
                    throw $status === 429 ? RateLimited::afterRetries($path, $attempt) : ServerUnavailable::afterRetries($path, $attempt, $status);
                }

                $attempt++;
                $this->pause($path, $status, $this->askedWait($path, $status, $response->header('Retry-After')), $attempt, $retries);

                continue;
            }

            throw BynderRequestFailed::status($path, $status);
        }
    }

    /**
     * Decode a successful answer as a JSON array.
     *
     * @param  Response  $response  The answer.
     * @param  string  $path  The API path, for the error message.
     * @return array<array-key, mixed> The decoded answer.
     *
     * @throws BynderRequestFailed When the body is not a JSON array or object.
     */
    private function decode(Response $response, string $path): array
    {
        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw BynderRequestFailed::unreadable($path, 'JSON');
        }

        return $decoded;
    }

    /**
     * The wait Bynder asks for in `Retry-After`, in milliseconds.
     *
     * @param  string  $path  The API path.
     * @param  int  $status  The HTTP status that is retried.
     * @param  ?string  $retryAfter  Bynder's `Retry-After` header.
     * @return ?int The wait, or null when the header is not a whole number of seconds.
     *
     * @throws RateLimited When a rate-limit asks for a wait longer than the limit.
     * @throws ServerUnavailable When a transient answer asks for a wait longer than the limit.
     */
    private function askedWait(string $path, int $status, ?string $retryAfter): ?int
    {
        // Read whole seconds, kept small enough for `Sleep` to count in microseconds however long Bynder asks
        $seconds = filter_var($retryAfter, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (! is_int($seconds)) {
            return null;
        }

        $seconds = min($seconds, intdiv(PHP_INT_MAX, 1_000_000));

        // Give up at once rather than retry sooner than Bynder asked
        $limit = $this->waitLimit->seconds;
        if ($limit !== null && $seconds > $limit) {
            throw $status === 429
                ? RateLimited::waitTooLong($path, $seconds, $limit)
                : ServerUnavailable::waitTooLong($path, $seconds, $limit, $status);
        }

        return $seconds * 1000;
    }

    /**
     * Wait before a retry, and log the retry without any header or query.
     *
     * @param  string  $path  The API path.
     * @param  ?int  $status  The HTTP status that is retried, or null for a failed connection.
     * @param  ?int  $asked  The wait Bynder asked for, in milliseconds, or null for none.
     * @param  int  $attempt  The retry about to be made, from 1.
     * @param  int  $retries  How many retries are allowed.
     */
    private function pause(string $path, ?int $status, ?int $asked, int $attempt, int $retries): void
    {
        // Wait as long as Bynder asked, else double the configured wait on each retry, cut to the limit
        $milliseconds = $asked ?? $this->waitLimit->cap($this->configuration->backoffMs() * 2 ** ($attempt - 1));

        // Name the path, the answer and the wait, and nothing that identifies the credentials
        $answer = $status === null ? 'no connection' : "HTTP {$status}";
        Log::warning("Bynder answered {$answer} for {$path}; retry {$attempt} of {$retries} in {$milliseconds} ms.");

        Sleep::for($milliseconds)->milliseconds();
    }

    /**
     * The bearer token: the permanent token, or a cached OAuth token.
     *
     * @return string The token.
     *
     * @throws AuthenticationFailed When the token endpoint refuses the client credentials.
     */
    private function token(): string
    {
        // Use the permanent token when one is set
        $permanent = $this->configuration->value('permanent_token');
        if ($permanent !== null) {
            return $permanent;
        }

        // Reuse a cached token until shortly before it expires
        $cached = $this->cache->get($this->tokenKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        return $this->configuration->usesAuthorizationCode() ? $this->refreshToken() : $this->fetchToken();
    }

    /**
     * Refresh an access token from the stored sign-in under the refresh lock
     * (UAMS-Web/aether-bynder#31), so concurrent requests refresh one at a
     * time: a request that waited uses the access token the one before it
     * cached rather than refreshing again, and a refused refresh cannot drop
     * a refresh token another request stored after it read its own.
     *
     * The lock is taken on the cache store that holds the tokens. A store
     * that offers no locks (of those Laravel ships, `apc`, `session` and
     * `storage`) refreshes without one.
     *
     * @return string The access token.
     *
     * @throws AuthenticationFailed When nobody has signed in, or the stored sign-in is refused.
     * @throws RateLimited When the token endpoint is rate-limited.
     * @throws ServerUnavailable When the token endpoint answers with a transient error, or another request's refresh holds the lock too long.
     */
    private function refreshToken(): string
    {
        // Without locks, refresh as before
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->refreshSignIn();
        }

        // Wait for any refresh already under way
        $lock = $store->lock('aether-bynder.refresh.'.hash('sha256', $this->configuration->baseUrl()."\n".$this->configuration->value('client_id')), self::REFRESH_LOCK_TTL);
        try {
            $lock->block(self::REFRESH_LOCK_WAIT);
        } catch (LockTimeoutException) {
            throw ServerUnavailable::refreshBusy(self::REFRESH_LOCK_WAIT);
        }

        try {
            // Use the access token a refresh that held the lock cached, if it has
            $cached = $this->cache->get($this->tokenKey());
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }

            return $this->refreshSignIn();
        } finally {
            $lock->release();
        }
    }

    /**
     * Refresh an access token from the stored sign-in and cache it, keeping
     * any new refresh token Bynder sends in place of the old one.
     *
     * A refused refresh token is dropped only while it is still the stored
     * one: when another request has meanwhile stored a newer one, as a
     * concurrent refresh that Bynder rotated does on a store with no locks,
     * the access token that request cached is used, or the refresh is sent
     * once more with the newer one, rather than dropping it. There is no
     * third try.
     *
     * @return string The access token.
     *
     * @throws AuthenticationFailed When nobody has signed in, or the stored sign-in is refused.
     * @throws RateLimited When the token endpoint is rate-limited.
     * @throws ServerUnavailable When the token endpoint answers with a transient error.
     */
    private function refreshSignIn(): string
    {
        // Nothing to refresh until a person has signed in
        $stored = $this->refreshTokens->get();
        if ($stored === null) {
            throw AuthenticationFailed::notSignedIn();
        }

        // Ask for an access token with the stored refresh token
        $response = $this->refreshRequest($stored);
        if ($this->refused($response)) {
            // Drop a refused sign-in unless another request stored a newer one meanwhile
            $current = $this->refreshTokens->get();
            if ($current === null || $current === $stored) {
                $this->dropRefused($stored, $response->status());
            }

            // Use the access token that request cached, if it has
            $cached = $this->cache->get($this->tokenKey());
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }

            // Otherwise try the newer refresh token, once
            $stored = $current;
            $response = $this->refreshRequest($stored);
            if ($this->refused($response)) {
                $this->dropRefused($stored, $response->status());
            }
        }

        if (! $response->successful()) {
            throw AuthenticationFailed::tokenRefused($response->status());
        }

        // Read the access token, and keep a new refresh token when Bynder sends one
        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw AuthenticationFailed::tokenRefused(null);
        }

        $refresh = $response->json('refresh_token');
        if (is_string($refresh) && $refresh !== '') {
            $this->refreshTokens->put($refresh);
        }

        $this->cacheToken($token, $response->json('expires_in'));

        return $token;
    }

    /**
     * Ask the token endpoint for an access token with a refresh token and the client's credentials.
     *
     * @param  string  $refreshToken  The refresh token.
     * @return Response The answer.
     *
     * @throws RateLimited When the token endpoint is rate-limited.
     * @throws ServerUnavailable When the token endpoint answers with a transient error.
     */
    private function refreshRequest(string $refreshToken): Response
    {
        return $this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->configuration->value('client_id'),
            'client_secret' => $this->configuration->value('client_secret'),
        ]);
    }

    /**
     * Whether the token endpoint refused a refresh token, which cannot then be used again.
     *
     * @param  Response  $response  The answer to the refresh.
     * @return bool True for HTTP 400 or 401.
     */
    private function refused(Response $response): bool
    {
        return in_array($response->status(), [400, 401], true);
    }

    /**
     * Drop a refused refresh token while it is still the stored one, and ask for a new sign-in.
     *
     * @param  string  $refused  The refresh token the token endpoint refused.
     * @param  int  $status  The HTTP status of the refusal.
     *
     * @throws AuthenticationFailed Always.
     */
    private function dropRefused(string $refused, int $status): never
    {
        // Leave a newer one another request stored
        if ($this->refreshTokens->get() === $refused) {
            $this->refreshTokens->forget();
        }

        throw AuthenticationFailed::signInExpired($status);
    }

    /**
     * Post to the token endpoint, raising a rate-limit or a transient answer
     * at once and returning every other answer.
     *
     * @param  array<string, ?string>  $form  The form fields.
     * @return Response The answer.
     *
     * @throws RateLimited When the token endpoint is rate-limited.
     * @throws ServerUnavailable When the token endpoint answers with a transient error.
     */
    private function tokenRequest(array $form): Response
    {
        // Post the form; a rate-limit or a transient answer is not a refusal of the credentials
        $response = $this->http->asForm()->acceptJson()->post($this->configuration->baseUrl().'/'.self::TOKEN_PATH, $form);
        $status = $response->status();
        if ($status === 429) {
            throw RateLimited::afterRetries(self::TOKEN_PATH, 0);
        }

        if (in_array($status, self::TRANSIENT, true)) {
            throw ServerUnavailable::afterRetries(self::TOKEN_PATH, 0, $status);
        }

        return $response;
    }

    /**
     * Cache an access token for its lifetime less the margin; the store keeps
     * nothing for a lifetime of 0 or less, or one that is not a number.
     *
     * @param  string  $token  The access token.
     * @param  mixed  $expiresIn  The `expires_in` of the token answer.
     */
    private function cacheToken(string $token, mixed $expiresIn): void
    {
        if (is_int($expiresIn)) {
            $this->cache->put($this->tokenKey(), $token, $expiresIn - self::EXPIRY_MARGIN);
        }
    }

    /**
     * What to check when Bynder refuses a request.
     *
     * @return string The credential, named for the person reading the error.
     */
    private function credential(): string
    {
        if ($this->configuration->usesPermanentToken()) {
            return 'BYNDER_PERMANENT_TOKEN';
        }

        return $this->configuration->usesAuthorizationCode()
            ? 'the Bynder sign-in in the Bynder utility'
            : 'BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET';
    }

    /**
     * Request a client-credentials token and cache it for its lifetime, less a margin.
     *
     * @return string The access token.
     *
     * @throws AuthenticationFailed When the token endpoint refuses the credentials or sends no token.
     */
    private function fetchToken(): string
    {
        // Ask the token endpoint for a client-credentials token
        $response = $this->http->asForm()->acceptJson()->post($this->configuration->baseUrl().'/'.self::TOKEN_PATH, [
            'grant_type' => 'client_credentials',
            'client_id' => $this->configuration->value('client_id'),
            'client_secret' => $this->configuration->value('client_secret'),
        ]);
        // A rate-limit or a transient answer is not a refusal of the credentials
        $status = $response->status();
        if ($status === 429) {
            throw RateLimited::afterRetries(self::TOKEN_PATH, 0);
        }

        if (in_array($status, self::TRANSIENT, true)) {
            throw ServerUnavailable::afterRetries(self::TOKEN_PATH, 0, $status);
        }

        if (! $response->successful()) {
            throw AuthenticationFailed::tokenRefused($status);
        }

        // Read the token and its lifetime
        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw AuthenticationFailed::tokenRefused(null);
        }

        // Cache it for its lifetime less the margin; the store keeps nothing for a lifetime of 0 or less
        $expiresIn = $response->json('expires_in');
        if (is_int($expiresIn)) {
            $this->cache->put($this->tokenKey(), $token, $expiresIn - self::EXPIRY_MARGIN);
        }

        return $token;
    }

    /**
     * The cache key of the OAuth token, per portal and client, and per grant
     * for an authorization-code sign-in.
     *
     * @return string The key.
     */
    private function tokenKey(): string
    {
        $key = 'aether-bynder.access-token.'.hash('sha256', $this->configuration->baseUrl()."\n".$this->configuration->value('client_id'));

        return $this->configuration->usesAuthorizationCode() ? $key.'.authorization-code' : $key;
    }

    /**
     * The API path of one asset, with its id encoded as a single path segment.
     *
     * @param  string  $id  The asset id.
     * @return string The path, ending in a slash.
     *
     * @throws InvalidArgumentException When the id is empty or only dots, which encoding cannot keep from naming another path.
     */
    private static function assetPath(string $id): string
    {
        // Refuse an id that would resolve to the media list or above it
        if (trim($id, '.') === '') {
            throw new InvalidArgumentException('A Bynder asset id cannot be empty or only dots.');
        }

        return 'api/v4/media/'.rawurlencode($id).'/';
    }

    /**
     * The total count of a search answer, when Bynder wraps the items with one.
     *
     * @param  array<array-key, mixed>  $answer  The decoded search answer.
     * @return ?int The total, or null when the answer carries none.
     */
    private static function total(array $answer): ?int
    {
        // Bynder reports the total as `total.count` beside the `media` list
        $total = $answer['total'] ?? null;
        $count = is_array($total) ? ($total['count'] ?? null) : null;

        return is_int($count) ? $count : null;
    }
}
