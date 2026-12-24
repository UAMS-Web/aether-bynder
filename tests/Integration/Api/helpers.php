<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use UAMSWeb\Aether\Bynder\Api\Media;

/**
 * Helpers shared by the API client's test files: Bynder's answers read from
 * fixtures, the fake token endpoint, and the requests the fake recorded.
 * Each test file that uses them requires this one, so a worker has them
 * whichever of those files it runs.
 */

/**
 * Read a JSON fixture of a Bynder answer.
 *
 * @param  string  $name  The fixture's file name, without `.json`.
 * @return array<array-key, mixed> The decoded answer.
 */
function bynderFixture(string $name): array
{
    $decoded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Bynder/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);

    return is_array($decoded) ? $decoded : [];
}

/**
 * The fake token endpoint's URL pattern.
 */
function bynderTokenUrl(): string
{
    return 'https://portal.example.test/v6/authentication/oauth2/token';
}

/**
 * A successful token answer.
 *
 * @param  string  $token  The access token.
 * @param  ?int  $expiresIn  Its lifetime in seconds, or null to leave the field out.
 * @return array<string, int|string> The answer's body.
 */
function bynderToken(string $token = 'oauth-token-1', ?int $expiresIn = 3600): array
{
    $body = ['access_token' => $token, 'token_type' => 'bearer'];
    if ($expiresIn !== null) {
        $body['expires_in'] = $expiresIn;
    }

    return $body;
}

/**
 * The requests sent so far whose URL contains a fragment.
 *
 * @param  string  $fragment  Part of the URL, such as `/v6/` or `/api/v4/media/`.
 * @return list<Request> The matching requests, in order.
 */
function bynderRequests(string $fragment): array
{
    return array_values(Http::recorded(static fn (Request $request): bool => str_contains($request->url(), $fragment))
        ->map(static fn (array $pair): Request => $pair[0])
        ->all());
}

/**
 * A request's query string, decoded.
 *
 * @param  Request  $request  The request.
 * @return array<array-key, mixed> The query parameters.
 */
function bynderQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return $query;
}

/**
 * Run a call and return what it throws, or null.
 *
 * @param  Closure(): mixed  $call  The call.
 * @return ?Throwable What it threw.
 */
function bynderThrown(Closure $call): ?Throwable
{
    try {
        $call();
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}

/**
 * The asset the `media` fixture normalizes to.
 */
function bynderFixtureMedia(): Media
{
    return new Media(
        id: 'A1B2C3D4-0000-4000-8000-000000000001',
        name: 'Campus aerial',
        type: 'image',
        description: 'The campus from the north.',
        thumbnails: [
            'mini' => 'https://portal.example.test/m/1/mini-campus.jpg',
            'thul' => 'https://portal.example.test/m/1/thul-campus.jpg',
            'webimage' => 'https://portal.example.test/m/1/web-campus.jpg',
        ],
        tags: ['campus', 'aerial'],
        metaproperties: [
            'photographer' => ['Jane Example'],
            'department' => ['Communications', 'Marketing'],
            'limitedrights' => ['Editorial use only'],
        ],
        copyright: '2026 UAMS',
        limited: true,
        limitedDate: '2027-01-31T00:00:00Z',
        watermarked: false,
        isPublic: true,
        archived: false,
        dateCreated: '2026-01-02T03:04:05Z',
        dateModified: '2026-02-03T04:05:06Z',
        width: 4000,
        height: 3000,
    );
}
