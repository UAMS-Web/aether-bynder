<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Exceptions\AuthenticationFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\Api\Exceptions\RateLimited;
use UAMSWeb\Aether\Bynder\Api\Exceptions\ServerUnavailable;
use UAMSWeb\Aether\Bynder\Api\Media;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * The Bynder asset browser's test page and the search it calls.
 *
 * Both are routes of the Bynder utility, so Statamic requires the
 * `access bynder utility` permission for them. A failed search answers with a
 * message written for an editor; the reason, which can name the settings to
 * check, goes only to the log.
 */
final class BrowserController extends CpController
{
    /**
     * The asset types Bynder files media under, in the order the filter lists them.
     */
    public const array TYPES = ['image', 'video', 'audio', 'document', '3d'];

    /**
     * How many assets one page of the grid holds.
     */
    public const int PAGE_SIZE = 24;

    /**
     * Render the page that opens the browser and shows the ids it returns.
     *
     * @return InertiaResponse The page.
     */
    public function show(): InertiaResponse
    {
        return Inertia::render('aether-bynder::BrowseBynder', [
            'searchUrl' => cp_route('utilities.bynder.media'),
            'types' => self::TYPES,
        ]);
    }

    /**
     * Search Bynder for one page of assets.
     *
     * @param  Request  $request  The search: `keyword`, `tags` (comma-separated), `types` and `page`.
     * @param  Client  $client  The API client.
     * @return JsonResponse The page of assets, or a readable message with HTTP 503.
     */
    public function media(Request $request, Client $client): JsonResponse
    {
        // Accept only the filters the browser sends
        $input = $request->validate([
            'keyword' => ['nullable', 'string', 'max:200'],
            'tags' => ['nullable', 'string', 'max:500'],
            'types' => ['nullable', 'array'],
            'types.*' => [Rule::in(self::TYPES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        /** @var list<string> $types */
        $types = $input['types'] ?? [];

        // Search, answering a failure with a message that names no setting; a missing page reads as 0, which the client raises to 1
        try {
            $page = $client->searchMedia(
                keyword: $request->string('keyword')->toString(),
                tags: self::tags($request->string('tags')->toString()),
                types: $types,
                page: $request->integer('page'),
                limit: self::PAGE_SIZE,
            );
        } catch (MissingConfiguration|BynderRequestFailed $exception) {
            Log::warning('The Bynder asset browser could not search: '.$exception->getMessage());

            return response()->json(['message' => self::failure($exception)], 503);
        }

        return response()->json([
            'items' => array_map(self::item(...), $page->items),
            'page' => $page->page,
            'limit' => $page->limit,
            'total' => $page->total,
        ]);
    }

    /**
     * The tags of a comma-separated list, trimmed, with blanks dropped.
     *
     * @param  string  $tags  The list.
     * @return list<string> The tags.
     */
    private static function tags(string $tags): array
    {
        $list = [];
        foreach (explode(',', $tags) as $tag) {
            $tag = trim($tag);
            if ($tag !== '') {
                $list[] = $tag;
            }
        }

        return $list;
    }

    /**
     * What the grid shows of an asset.
     *
     * @param  Media  $media  The asset.
     * @return array{id: string, name: string, type: string, thumbnail: ?string, width: ?int, height: ?int} The fields.
     */
    private static function item(Media $media): array
    {
        return [
            'id' => $media->id,
            'name' => $media->name,
            'type' => $media->type,
            'thumbnail' => $media->thumbnails['thul'] ?? $media->thumbnails['webimage'] ?? $media->thumbnails['mini'] ?? null,
            'width' => $media->width,
            'height' => $media->height,
        ];
    }

    /**
     * A message an editor can act on, for a failed search.
     *
     * @param  MissingConfiguration|BynderRequestFailed  $exception  The failure.
     * @return string The message.
     */
    private static function failure(MissingConfiguration|BynderRequestFailed $exception): string
    {
        // Name the failure by its kind; one test per kind pins each message
        if ($exception instanceof MissingConfiguration) {
            return __('Bynder is not set up yet. Ask an administrator to check the Bynder utility.');
        }

        if ($exception instanceof AuthenticationFailed) {
            return __("Bynder did not accept the add-on's sign-in. Ask an administrator to check the Bynder utility.");
        }

        if ($exception instanceof RateLimited) {
            return __('Bynder is handling too many requests. Try again in a few minutes.');
        }

        if ($exception instanceof ServerUnavailable) {
            return __('Bynder could not be reached. Try again shortly.');
        }

        return __('Bynder could not be searched. Try again, or ask an administrator to check the logs.');
    }
}
