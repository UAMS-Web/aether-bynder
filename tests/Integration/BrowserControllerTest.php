<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Statamic\Auth\File\User as FileUser;

/**
 * The asset browser's test page and search, served as routes of the Bynder
 * utility. Every Bynder request is faked.
 *
 * @command  vendor/bin/pest tests/Integration/BrowserControllerTest.php
 */
beforeEach(function (): void {
    // Refuse any request a test does not fake, record waits, and hold tokens in a fresh array cache
    Http::preventStrayRequests();
    Sleep::fake();
    config()->set('cache.default', 'array');
    Cache::flush();

    // Connect with a permanent token to a fake portal, with no retries
    config()->set('aether-bynder', [
        'domain' => 'portal.example.test',
        'client_id' => null,
        'client_secret' => null,
        'permanent_token' => 'permanent-token-value',
        'container' => null,
        'retries' => 0,
        'backoff_ms' => 100,
    ]);
});

/**
 * A Control Panel user, super or without any permission.
 *
 * @param  bool  $super  Whether the user is a super user.
 * @return FileUser The user.
 */
function bbrUser(bool $super = true): FileUser
{
    // Build the user one call at a time, since the fluent setters return mixed
    $user = new FileUser;
    $user->id($super ? 'bynder-admin' : 'bynder-editor');
    $user->email($super ? 'admin@example.test' : 'editor@example.test');
    if ($super) {
        $user->makeSuper();
    }

    return $user;
}

/**
 * Search through the browser's endpoint as a super user.
 *
 * @param  array<array-key, mixed>  $query  The query string.
 * @return TestResponse<JsonResponse> The response.
 */
function bbrSearch(array $query = []): TestResponse
{
    // Visit the media route with the query
    $url = cp_route('utilities.bynder.media', $query);

    return test()->actingAs(bbrUser())->getJson(is_string($url) ? $url : '');
}

/**
 * The query string Bynder received in the one search request.
 *
 * @return array<array-key, mixed> The query parameters.
 */
function bbrSentQuery(): array
{
    // Find the one request and decode its query
    $requests = Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/api/v4/media/'));
    if ($requests->count() !== 1) {
        throw new RuntimeException('Expected one search request, saw '.$requests->count().'.');
    }

    $first = $requests->first();
    $url = $first === null ? '' : $first[0]->url();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

/**
 * Answer searches with assets.
 *
 * @param  list<array<string, mixed>>  $items  The media items.
 */
function bbrFakeMedia(array $items): void
{
    Http::fake(['portal.example.test/api/v4/media/*' => Http::response($items)]);
}

it('renders the test page with the search URL and the types', function (): void {
    // Visit the page
    $url = cp_route('utilities.bynder.browse');
    $response = test()->actingAs(bbrUser())->get(is_string($url) ? $url : '');

    // Expect the browser page with the search route and the types in filter order
    $response->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('aether-bynder::BrowseBynder')
        ->where('searchUrl', cp_route('utilities.bynder.media'))
        ->where('types', ['image', 'video', 'audio', 'document', '3d']));
    Http::assertNothingSent();
});

it('serves the page and the search only to users who may open the utility', function (string $route): void {
    // Visit as a user who may enter the Control Panel and nothing more
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === 'access cp' ? true : null);
    $url = cp_route($route);
    $response = test()->actingAs(bbrUser(false))->get(is_string($url) ? $url : '');

    // Expect Statamic's refusal, a redirect to the dashboard with its error, and nothing asked of Bynder
    $index = cp_route('index');
    $response->assertRedirect(is_string($index) ? $index : '')->assertSessionHas('error', 'This action is unauthorized.');
    Http::assertNothingSent();
})->with(['utilities.bynder.browse', 'utilities.bynder.media']);

it('opens the page to a user granted the utility and nothing else', function (): void {
    // Grant the same user the Control Panel and the utility
    Gate::before(static fn (mixed $user, string $ability): ?bool => in_array($ability, ['access cp', 'access bynder utility'], true) ? true : null);
    $url = cp_route('utilities.bynder.browse');

    // Expect the page
    test()->actingAs(bbrUser(false))->get(is_string($url) ? $url : '')->assertOk();
});

it('lists a page of assets as the grid shows them', function (): void {
    // Answer with assets carrying different thumbnail sizes
    bbrFakeMedia([
        ['id' => 'A1', 'name' => 'Campus', 'type' => 'image', 'width' => 4000, 'height' => '3000', 'thumbnails' => ['mini' => 'https://cdn.example.test/mini-a1.jpg', 'thul' => 'https://cdn.example.test/thul-a1.jpg', 'webimage' => 'https://cdn.example.test/web-a1.jpg']],
        ['id' => 'A2', 'name' => 'Clinic', 'type' => 'video', 'thumbnails' => ['mini' => 'https://cdn.example.test/mini-a2.jpg', 'webimage' => 'https://cdn.example.test/web-a2.jpg']],
        ['id' => 'A3', 'type' => 'document', 'thumbnails' => ['mini' => 'https://cdn.example.test/mini-a3.jpg']],
        ['id' => 'A4', 'name' => 'Audio', 'type' => 'audio'],
    ]);

    // Search with no filters
    $response = bbrSearch();

    // Expect each asset with its largest grid thumbnail and its dimensions, on page 1 of 24
    $response->assertOk()->assertExactJson([
        'items' => [
            ['id' => 'A1', 'name' => 'Campus', 'type' => 'image', 'thumbnail' => 'https://cdn.example.test/thul-a1.jpg', 'width' => 4000, 'height' => 3000],
            ['id' => 'A2', 'name' => 'Clinic', 'type' => 'video', 'thumbnail' => 'https://cdn.example.test/web-a2.jpg', 'width' => null, 'height' => null],
            ['id' => 'A3', 'name' => 'A3', 'type' => 'document', 'thumbnail' => 'https://cdn.example.test/mini-a3.jpg', 'width' => null, 'height' => null],
            ['id' => 'A4', 'name' => 'Audio', 'type' => 'audio', 'thumbnail' => null, 'width' => null, 'height' => null],
        ],
        'page' => 1,
        'limit' => 24,
        'total' => null,
    ]);
    expect(bbrSentQuery())->toBe(['page' => '1', 'limit' => '24', 'total' => '1']);
});

it('passes the keyword, the tags, the types and the page to Bynder', function (): void {
    // Answer with the total beside the media
    Http::fake(['portal.example.test/api/v4/media/*' => Http::response(['total' => ['count' => 73], 'media' => []])]);

    // Search with every filter, tags padded and with a blank among them
    $response = bbrSearch(['keyword' => 'campus', 'tags' => ' aerial, ,north ,', 'types' => ['image', 'video'], 'page' => 3]);

    // Expect the filters forwarded, and the page and total answered
    $response->assertOk()
        ->assertJsonPath('page', 3)
        ->assertJsonPath('total', 73)
        ->assertJsonPath('items', []);
    expect(bbrSentQuery())->toBe(['keyword' => 'campus', 'tags' => 'aerial,north', 'type' => 'image,video', 'page' => '3', 'limit' => '24', 'total' => '1']);
});

it('rejects a filter the browser never sends', function (array $query, string $field): void {
    // Search with the bad filter
    $response = bbrSearch($query);

    // Expect a validation error on that field, and nothing asked of Bynder
    $response->assertUnprocessable()->assertJsonValidationErrors([$field]);
    Http::assertNothingSent();
})->with([
    'an unknown type' => [['types' => ['spreadsheet']], 'types.0'],
    'types that are not a list' => [['types' => 'image'], 'types'],
    'page 0' => [['page' => 0], 'page'],
    'a page past the last' => [['page' => 10001], 'page'],
    'a page that is not a number' => [['page' => 'next'], 'page'],
    'a keyword past 200 characters' => [['keyword' => str_repeat('k', 201)], 'keyword'],
    'tags past 500 characters' => [['tags' => str_repeat('t', 501)], 'tags'],
    'a keyword that is a list' => [['keyword' => ['campus']], 'keyword'],
    'tags that are a list' => [['tags' => ['aerial']], 'tags'],
    'a type that is a list' => [['types' => [['image']]], 'types.0'],
]);

it('treats empty filters as no filter', function (): void {
    // Answer with no assets
    bbrFakeMedia([]);

    // Search with every filter empty, as a cleared form sends them
    $response = bbrSearch(['keyword' => '', 'tags' => '', 'types' => '', 'page' => '']);

    // Expect the first page with no filters
    $response->assertOk();

    expect(bbrSentQuery())->toBe(['page' => '1', 'limit' => '24', 'total' => '1']);
});

it('accepts filters at their limits', function (): void {
    // Answer with no assets
    bbrFakeMedia([]);

    // Search at each bound
    $response = bbrSearch(['keyword' => str_repeat('k', 200), 'tags' => str_repeat('t', 500), 'page' => 10000, 'types' => ['3d', 'audio', 'document']]);

    // Expect the search made
    $response->assertOk();

    expect(bbrSentQuery()['page'])->toBe('10000');
});

it('answers a failed search with a message that names no setting, and logs the reason', function (Closure $arrange, string $message, string $logged): void {
    // Collect the log, and arrange the failure
    $log = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$log): void {
        $log[] = $event->level.' '.$event->message;
    });
    $arrange();

    // Search
    $response = bbrSearch(['keyword' => 'campus']);

    // Expect the readable message with HTTP 503, nothing of the settings in it, and the reason in the log
    $response->assertStatus(503)->assertExactJson(['message' => $message]);
    expect((string) $response->getContent())->not->toContain('BYNDER_')
        ->not->toContain('permanent-token-value')
        ->not->toContain('portal.example.test')
        ->and($log)->toBe(['warning The Bynder asset browser could not search: '.$logged]);
})->with([
    'not configured' => [
        static fn () => config()->set('aether-bynder.domain'),
        'Bynder is not set up yet. Ask an administrator to check the Bynder utility.',
        'The Bynder connection is not configured. Set BYNDER_DOMAIN in the environment.',
    ],
    'credentials refused' => [
        static fn () => Http::fake(['portal.example.test/api/v4/media/*' => Http::response([], 401)]),
        "Bynder did not accept the add-on's sign-in. Ask an administrator to check the Bynder utility.",
        'Bynder refused the request for api/v4/media/ with HTTP 401. Check BYNDER_PERMANENT_TOKEN and the scopes the portal grants them.',
    ],
    'rate-limited' => [
        static fn () => Http::fake(['portal.example.test/api/v4/media/*' => Http::response([], 429)]),
        'Bynder is handling too many requests. Try again in a few minutes.',
        'Bynder rate-limited the request for api/v4/media/ after 0 retries. Bynder pauses a client that exceeds its limit; try again in a few minutes.',
    ],
    'unavailable' => [
        static fn () => Http::fake(['portal.example.test/api/v4/media/*' => Http::response([], 503)]),
        'Bynder could not be reached. Try again shortly.',
        'Bynder was unavailable for api/v4/media/ after 0 retries (last: HTTP 503).',
    ],
    'any other failure' => [
        static fn () => Http::fake(['portal.example.test/api/v4/media/*' => Http::response([], 400)]),
        'Bynder could not be searched. Try again, or ask an administrator to check the logs.',
        'Bynder answered HTTP 400 for api/v4/media/.',
    ],
]);
