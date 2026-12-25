<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Exceptions\AuthenticationFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\NotFound;
use UAMSWeb\Aether\Bynder\Api\Media;
use UAMSWeb\Aether\Bynder\Api\Metaproperty;
use UAMSWeb\Aether\Bynder\Api\MetapropertyOption;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

// The client's test helpers, declared once whichever of its test files a worker loads first
require_once __DIR__.'/helpers.php';

/**
 * The API client normalizes Bynder's answers, authenticates, refreshes a
 * refused token once, retries rate-limits and transient answers with backoff,
 * and logs nothing that identifies the credentials. Every request is faked:
 * a request no fake answers fails the test.
 *
 * @command  vendor/bin/pest tests/Integration/Api/ClientTest.php
 */
beforeEach(function (): void {
    // Refuse any request a test does not fake, and record waits instead of sleeping
    Http::preventStrayRequests();
    Sleep::fake();

    // Hold tokens in a fresh array cache
    config()->set('cache.default', 'array');
    Cache::flush();

    // Configure an OAuth client on a fake portal, with short, countable waits
    config()->set('aether-bynder', [
        'domain' => 'portal.example.test',
        'client_id' => 'client-id-value',
        'client_secret' => 'client-secret-value',
        'permanent_token' => null,
        'container' => null,
        'retries' => 3,
        'backoff_ms' => 100,
    ]);
});

it('searches media with every filter and normalizes each item', function (): void {
    // Answer the token request and the search
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([bynderFixture('media')]),
    ]);

    // Search with every filter
    $page = app(Client::class)->searchMedia('  campus ', ['campus', 'aerial'], ['image', 'video'], 2, 25);

    // Expect the normalized item and the page as asked for
    expect($page->items)->toEqual([bynderFixtureMedia()])
        ->and($page->page)->toBe(2)
        ->and($page->limit)->toBe(25)
        ->and($page->total)->toBeNull();

    // Expect one search request with the filters, the total flag and the OAuth token
    $requests = bynderRequests('/api/v4/media/');
    expect($requests)->toHaveCount(1)
        ->and(strtok($requests[0]->url(), '?'))->toBe('https://portal.example.test/api/v4/media/')
        ->and(bynderQuery($requests[0]))->toBe(['keyword' => 'campus', 'tags' => 'campus,aerial', 'type' => 'image,video', 'page' => '2', 'limit' => '25', 'total' => '1'])
        ->and($requests[0]->header('Authorization'))->toBe(['Bearer oauth-token-1'])
        ->and($requests[0]->method())->toBe('GET');
});

it('leaves empty filters out and keeps the page and limit in range', function (int $page, int $limit, int $sentPage, int $sentLimit): void {
    // Answer with no assets
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([]),
    ]);

    // Search with no filters
    $result = app(Client::class)->searchMedia('   ', [], [], $page, $limit);

    // Expect only paging in the query, clamped, and the same values on the page
    expect(bynderQuery(bynderRequests('/api/v4/media/')[0]))->toBe(['page' => (string) $sentPage, 'limit' => (string) $sentLimit, 'total' => '1'])
        ->and($result->page)->toBe($sentPage)
        ->and($result->limit)->toBe($sentLimit)
        ->and($result->items)->toBe([]);
})->with([
    'below range' => [0, 0, 1, 1],
    'negative page' => [-3, 10, 1, 10],
    'above the maximum limit' => [4, 5000, 4, 1000],
    'at the bounds' => [1, 1000, 1, 1000],
]);

it('searches every asset, first page of 50, when called with no arguments', function (): void {
    // Answer with no assets
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([]),
    ]);

    // Search with the defaults
    $page = app(Client::class)->searchMedia();

    // Expect no keyword and the default page and size
    expect(bynderQuery(bynderRequests('/api/v4/media/')[0]))->toBe(['page' => '1', 'limit' => '50', 'total' => '1'])
        ->and($page->page)->toBe(1)
        ->and($page->limit)->toBe(50);
});

it('reads the items and the total when Bynder wraps them', function (): void {
    // Answer with the total beside the media
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(['total' => ['count' => 42], 'media' => [bynderFixture('media')]]),
    ]);

    // Search
    $page = app(Client::class)->searchMedia('campus');

    // Expect the total and the item
    expect($page->total)->toBe(42)
        ->and($page->items)->toEqual([bynderFixtureMedia()]);
});

it('reads no total when the wrapper does not carry a count', function (mixed $total): void {
    // Answer with a total that is not a count
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(['total' => $total, 'media' => []]),
    ]);

    // Expect no total
    expect(app(Client::class)->searchMedia()->total)->toBeNull();
})->with([
    'a bare number' => [42],
    'a count that is not a number' => [['count' => '42']],
]);

it('rejects a search answer that is not a list of media', function (array $answer): void {
    // Answer with something other than media
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response($answer),
    ]);

    // Expect a clear error naming the path
    $thrown = bynderThrown(fn () => app(Client::class)->searchMedia());
    expect($thrown)->toBeInstanceOf(BynderRequestFailed::class)
        ->and($thrown?->getMessage())->toBe("Bynder's answer for api/v4/media/ did not hold a list of media.");
})->with([
    'an object without media' => [['unexpected' => true]],
    'media that is not a list' => [['media' => 'none']],
    'a list holding a string' => [['not media']],
]);

it('rejects a media item without an id', function (): void {
    // Answer with an item that has no id
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([['name' => 'No id']]),
    ]);

    // Expect a clear error
    expect(bynderThrown(fn () => app(Client::class)->searchMedia())?->getMessage())
        ->toBe("Bynder's answer for api/v4/media/ did not hold a media id.");
});

it('fetches one asset by its encoded id', function (): void {
    // Answer with the asset
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch an id that needs encoding
    $media = app(Client::class)->media('a/b c');

    // Expect the asset, fetched from the encoded path with its file versions
    expect($media)->toEqual(bynderFixtureMedia())
        ->and(bynderRequests('/api/v4/media/')[0]->url())->toBe('https://portal.example.test/api/v4/media/a%2Fb%20c/?versions=1');
});

it('reads the id of the active original among the file versions', function (mixed $items, ?string $expected): void {
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(['id' => 'A1', 'mediaItems' => $items]),
    ]);

    expect(app(Client::class)->media('A1')->originalItem)->toBe($expected);
})->with([
    'the active original' => [[['id' => 'V1', 'type' => 'original', 'active' => 0], ['id' => 'V2', 'type' => 'original', 'active' => 1]], 'V2'],
    'an id sent as a number, active as true' => [[['id' => 42, 'type' => 'original', 'active' => true]], '42'],
    'only an inactive original' => [[['id' => 'V1', 'type' => 'original', 'active' => 0]], null],
    'an active item that is not the original' => [[['id' => 'D1', 'type' => 'additional', 'active' => 1]], null],
    'an entry that is not an object' => [['V1', ['id' => 'V2', 'type' => 'original', 'active' => 1]], 'V2'],
    'no versions' => [null, null],
    'versions that are not a list' => ['V1', null],
]);

it('names an asset by its id when Bynder sends no name, and reads flags and numbers', function (): void {
    // Answer with a sparse asset whose id is a number and whose flags are booleans and strings
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([
            'id' => 1234,
            0 => 'a field with a number for its name',
            'limited' => true,
            'watermarked' => '1',
            'isPublic' => 'yes',
            'archive' => 2,
            'thumbnails' => ['mini' => '', 'thul' => 5, 0 => 'https://portal.example.test/indexed.jpg'],
            'tags' => 'solo',
            'description' => '   ',
            'width' => 0,
            'height' => '12px',
        ]),
    ]);

    // Fetch it
    $media = app(Client::class)->media('1234');

    // Expect the id as the name, and only well-formed values kept
    expect($media)->toEqual(new Media(
        id: '1234',
        name: '1234',
        type: '',
        description: null,
        thumbnails: [],
        tags: ['solo'],
        metaproperties: [],
        copyright: null,
        limited: true,
        limitedDate: null,
        watermarked: true,
        isPublic: false,
        archived: false,
        dateCreated: null,
        dateModified: null,
        width: null,
        height: null,
    ));
});

it('keeps a width or height only when it is a whole number above zero', function (mixed $sent, ?int $expected): void {
    // Answer with an asset whose dimensions are the value under test
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(['id' => 'A1', 'width' => $sent, 'height' => $sent]),
    ]);

    // Fetch it
    $media = app(Client::class)->media('A1');

    // Expect the same strict result for both, since a loose comparison takes 0 for null
    expect($media->width)->toBe($expected)
        ->and($media->height)->toBe($expected);
})->with([
    'zero' => [0, null],
    'zero as text' => ['0', null],
    'one' => [1, 1],
    'one as text' => ['1', 1],
    'two' => [2, 2],
    'negative' => [-1, null],
    'a fraction' => [1.5, null],
]);

it('asks for a download URL', function (): void {
    // Answer with the download location
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(['s3_file' => 'https://files.example.test/original.jpg']),
    ]);

    // Ask for the URL
    $url = app(Client::class)->downloadUrl('A1B2');

    // Expect the URL, from the download path
    expect($url)->toBe('https://files.example.test/original.jpg')
        ->and(bynderRequests('/api/v4/media/')[0]->url())->toBe('https://portal.example.test/api/v4/media/A1B2/download/');
});

it('rejects a download answer without a URL', function (): void {
    // Answer without the location
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(['other' => 'value']),
    ]);

    // Expect a clear error
    expect(bynderThrown(fn () => app(Client::class)->downloadUrl('A1B2'))?->getMessage())
        ->toBe("Bynder's answer for api/v4/media/A1B2/download/ did not hold a download URL.");
});

it('lists the metaproperties with their options', function (): void {
    // Answer with the fixture
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/metaproperties/*' => Http::response(bynderFixture('metaproperties')),
    ]);

    // List them
    $metaproperties = app(Client::class)->metaproperties();

    // Expect each metaproperty normalized, keeping only options with an id
    expect($metaproperties)->toEqual([
        new Metaproperty('11111111-0000-4000-8000-000000000001', 'photographer', 'Photographer', 'text', []),
        new Metaproperty('22222222-0000-4000-8000-000000000002', 'department', 'Department', 'select', [
            new MetapropertyOption('33333333-0000-4000-8000-000000000003', 'communications', 'Communications'),
            new MetapropertyOption('44444444-0000-4000-8000-000000000004', 'marketing', 'marketing'),
        ]),
        new Metaproperty('55555555-0000-4000-8000-000000000005', 'unnamed', 'unnamed', null, []),
    ]);

    // Expect the request to ask for the options
    $request = bynderRequests('/api/v4/metaproperties/')[0];
    expect(strtok($request->url(), '?'))->toBe('https://portal.example.test/api/v4/metaproperties/')
        ->and(bynderQuery($request))->toBe(['options' => '1']);
});

it('names an option by its id when it has no name', function (): void {
    // Answer with an option that carries only an id
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/metaproperties/*' => Http::response(['tone' => ['id' => 'M1', 'options' => [['id' => 'O1']]]]),
    ]);

    // Expect the id as the option's name and label
    expect(app(Client::class)->metaproperties()[0]->options)->toEqual([new MetapropertyOption('O1', 'O1', 'O1')]);
});

it('names a metaproperty filed under a number by that number', function (): void {
    // Answer with a metaproperty keyed by a number and carrying no name
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/metaproperties/*' => Http::response(['7' => ['id' => 'M7']]),
    ]);

    // Expect the key, as a string, for its name and label
    expect(app(Client::class)->metaproperties())->toEqual([new Metaproperty('M7', '7', '7', null, [])]);
});

it('rejects metaproperties it cannot read', function (array $answer, string $expected): void {
    // Answer with a malformed metaproperty
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/metaproperties/*' => Http::response($answer),
    ]);

    // Expect a clear error
    expect(bynderThrown(fn () => app(Client::class)->metaproperties())?->getMessage())
        ->toBe("Bynder's answer for api/v4/metaproperties/ did not hold {$expected}.");
})->with([
    'an entry that is not an object' => [['tone' => 'warm'], 'a list of metaproperties'],
    'an entry without an id' => [['tone' => ['name' => 'tone']], 'a metaproperty id'],
]);

it('rejects a successful answer that is not JSON', function (): void {
    // Answer with plain text
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response('not json', 200),
    ]);

    // Expect a clear error
    expect(bynderThrown(fn () => app(Client::class)->media('A1B2'))?->getMessage())
        ->toBe("Bynder's answer for api/v4/media/A1B2/ did not hold JSON.");
});

it('requests a client-credentials token once and reuses it', function (): void {
    // Answer the token request and two fetches
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch twice
    app(Client::class)->media('A1B2');
    app(Client::class)->media('A1B2');

    // Expect one form-encoded token request carrying the client credentials
    $tokenRequests = bynderRequests('/v6/');
    expect($tokenRequests)->toHaveCount(1)
        ->and($tokenRequests[0]->method())->toBe('POST')
        ->and($tokenRequests[0]->isForm())->toBeTrue()
        ->and($tokenRequests[0]->data())->toBe(['grant_type' => 'client_credentials', 'client_id' => 'client-id-value', 'client_secret' => 'client-secret-value'])
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(2);
});

it('caches the token under a key for the portal and the client', function (): void {
    // Answer the token request and a fetch
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch
    app(Client::class)->media('A1B2');

    // Expect the token under the key hashed from the base URL and the client id
    expect(Cache::get('aether-bynder.access-token.'.hash('sha256', "https://portal.example.test\nclient-id-value")))->toBe('oauth-token-1');
});

it('requests a token when the cached one is empty', function (): void {
    // Leave an empty token in the cache
    Cache::put('aether-bynder.access-token.'.hash('sha256', "https://portal.example.test\nclient-id-value"), '', 3600);
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch
    app(Client::class)->media('A1B2');

    // Expect a token request, and the fetched token sent
    expect(bynderRequests('/v6/'))->toHaveCount(1)
        ->and(bynderRequests('/api/v4/media/')[0]->header('Authorization'))->toBe(['Bearer oauth-token-1']);
});

it('takes the domain with a scheme and trailing slash', function (): void {
    // Give the domain as a URL
    config()->set('aether-bynder.domain', 'HTTPS://portal.example.test//');
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch an asset
    app(Client::class)->media('A1B2');

    // Expect both requests on the plain HTTPS host
    expect(bynderRequests('/v6/')[0]->url())->toBe(bynderTokenUrl())
        ->and(bynderRequests('/api/v4/media/')[0]->url())->toBe('https://portal.example.test/api/v4/media/A1B2/?versions=1');
});

it('requests a new token a minute before the cached one expires', function (int $elapsed, int $tokenRequests): void {
    // Answer with an hour-long token
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch, let time pass, fetch again
    app(Client::class)->media('A1B2');
    $this->travel($elapsed)->seconds();
    app(Client::class)->media('A1B2');

    // Expect a second token request only once the cache has let the token go
    expect(bynderRequests('/v6/'))->toHaveCount($tokenRequests);
})->with([
    'before the margin' => [3539, 1],
    'after the margin' => [3541, 2],
]);

it('does not cache a token that would not outlive the margin', function (?int $expiresIn): void {
    // Answer with a short-lived token, or one with no lifetime
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken('oauth-token-1', $expiresIn)),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch twice
    app(Client::class)->media('A1B2');
    app(Client::class)->media('A1B2');

    // Expect a token request for each fetch
    expect(bynderRequests('/v6/'))->toHaveCount(2);
})->with([
    'exactly the margin' => [60],
    'no lifetime' => [null],
]);

it('refreshes a refused token once and retries the request', function (): void {
    // Refuse the first token, accept the second
    Http::fake([
        bynderTokenUrl() => Http::sequence()->push(bynderToken('oauth-token-1'))->push(bynderToken('oauth-token-2')),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 401)->push(bynderFixture('media')),
    ]);

    // Fetch
    $media = app(Client::class)->media('A1B2');

    // Expect the asset, fetched with the second token after a second token request
    $requests = bynderRequests('/api/v4/media/');
    expect($media)->toEqual(bynderFixtureMedia())
        ->and(bynderRequests('/v6/'))->toHaveCount(2)
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]->header('Authorization'))->toBe(['Bearer oauth-token-1'])
        ->and($requests[1]->header('Authorization'))->toBe(['Bearer oauth-token-2']);
    Sleep::assertNeverSlept();
});

it('raises an authentication error when the fresh token is refused too', function (): void {
    // Refuse every request
    Http::fake([
        bynderTokenUrl() => Http::sequence()->push(bynderToken('oauth-token-1'))->push(bynderToken('oauth-token-2')),
        'portal.example.test/api/v4/media/*' => Http::response([], 401),
    ]);

    // Expect the authentication error after exactly one refresh
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(AuthenticationFailed::class)
        ->and($thrown?->getMessage())->toBe('Bynder refused the request for api/v4/media/A1B2/ with HTTP 401. Check BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET and the scopes the portal grants them.')
        ->and($thrown?->getCode())->toBe(401)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(2)
        ->and(bynderRequests('/v6/'))->toHaveCount(2);
});

it('uses the permanent token and does not refresh it', function (): void {
    // Configure a permanent token, and refuse the request
    config()->set('aether-bynder.permanent_token', 'permanent-token-value');
    Http::fake([
        'portal.example.test/api/v4/media/*' => Http::response([], 401),
    ]);

    // Expect the authentication error naming the permanent token, after one request and no token request
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    $requests = bynderRequests('/api/v4/media/');
    expect($thrown)->toBeInstanceOf(AuthenticationFailed::class)
        ->and($thrown?->getMessage())->toBe('Bynder refused the request for api/v4/media/A1B2/ with HTTP 401. Check BYNDER_PERMANENT_TOKEN and the scopes the portal grants them.')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]->header('Authorization'))->toBe(['Bearer permanent-token-value'])
        ->and(bynderRequests('/v6/'))->toHaveCount(0);
});

it('raises an authentication error on a forbidden answer without refreshing', function (): void {
    // Forbid the request
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], 403),
    ]);

    // Expect the authentication error after one request
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(AuthenticationFailed::class)
        ->and($thrown?->getCode())->toBe(403)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(1)
        ->and(bynderRequests('/v6/'))->toHaveCount(1);
});

it('raises an authentication error when the token endpoint refuses or sends no token', function (array $answer, int $status, string $message, int $code): void {
    // Answer the token request with a refusal or without a token
    Http::fake([
        bynderTokenUrl() => Http::response($answer, $status),
    ]);

    // Expect the authentication error, and no API request
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(AuthenticationFailed::class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and($thrown?->getCode())->toBe($code)
        ->and(bynderRequests('/api/v4/'))->toHaveCount(0);
})->with([
    'refused' => [['error' => 'invalid_client'], 401, "Bynder's token endpoint refused it with HTTP 401. Check BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.", 401],
    'no token' => [['token_type' => 'bearer'], 200, "Bynder's token endpoint answered without an access token. Check BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.", 0],
    'an empty token' => [['access_token' => ''], 200, "Bynder's token endpoint answered without an access token. Check BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.", 0],
]);

it('refuses an asset id that is empty or only dots, before any request', function (string $id): void {
    // Expect the refusal from both asset calls, and nothing sent
    expect(bynderThrown(fn () => app(Client::class)->media($id)))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(bynderThrown(fn () => app(Client::class)->downloadUrl($id))?->getMessage())->toBe('A Bynder asset id cannot be empty or only dots.');
    Http::assertNothingSent();
})->with(['', '.', '..']);

it('keeps an id with dots among other characters', function (): void {
    // Answer with the asset
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response(bynderFixture('media')),
    ]);

    // Fetch an id with dots in it
    app(Client::class)->media('.a.');

    // Expect it encoded as one segment
    expect(bynderRequests('/api/v4/media/')[0]->url())->toBe('https://portal.example.test/api/v4/media/.a./?versions=1');
});

it('raises a not-found error without retrying', function (): void {
    // Answer that the asset does not exist
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], 404),
    ]);

    // Expect the typed error after one request
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(NotFound::class)
        ->and($thrown?->getMessage())->toBe('Bynder found nothing at api/v4/media/A1B2/.')
        ->and($thrown?->getCode())->toBe(404)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('raises a request error for any other answer without retrying', function (): void {
    // Answer with a client error the client does not handle otherwise
    Http::fake([
        bynderTokenUrl() => Http::response(bynderToken()),
        'portal.example.test/api/v4/media/*' => Http::response([], 400),
    ]);

    // Expect the base error after one request
    $thrown = bynderThrown(fn () => app(Client::class)->media('A1B2'));
    expect($thrown)->toBeInstanceOf(BynderRequestFailed::class)
        ->and($thrown instanceof Throwable ? $thrown::class : null)->toBe(BynderRequestFailed::class)
        ->and($thrown?->getMessage())->toBe('Bynder answered HTTP 400 for api/v4/media/A1B2/.')
        ->and($thrown?->getCode())->toBe(400)
        ->and(bynderRequests('/api/v4/media/'))->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('logs each retry without a header, a token or a secret', function (): void {
    // Collect every log message and its context
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
    });

    // Rate-limit once, then refuse twice so a token is refreshed and an error is raised
    Http::fake([
        bynderTokenUrl() => Http::sequence()->push(bynderToken('oauth-token-1'))->push(bynderToken('oauth-token-2')),
        'portal.example.test/api/v4/media/*' => Http::sequence()->push([], 429)->push([], 401)->push([], 401),
    ]);
    $thrown = bynderThrown(fn () => app(Client::class)->searchMedia('campus'));

    // Expect exactly the retry warning, which names only the path, the status and the wait
    expect($logged)->toBe(['warning Bynder answered HTTP 429 for api/v4/media/; retry 1 of 3 in 100 ms. []']);

    // Expect no credential in any log line or in the error
    foreach (['client-id-value', 'client-secret-value', 'oauth-token-1', 'oauth-token-2', 'Bearer', 'campus'] as $secret) {
        expect(implode("\n", $logged))->not->toContain($secret)
            ->and((string) $thrown?->getMessage())->not->toContain($secret);
    }
});

it('fails on missing settings before sending any request', function (): void {
    // Clear the domain
    config()->set('aether-bynder.domain');

    // Expect the configuration's own error, and nothing sent
    expect(bynderThrown(fn () => app(Client::class)->searchMedia()))->toBeInstanceOf(MissingConfiguration::class);
    Http::assertNothingSent();
});
