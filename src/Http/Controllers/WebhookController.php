<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\Sync\SyncAsset;

/**
 * Accepts a Bynder change notice and queues a sync of the asset it names
 * (UAMS-Web/aether-bynder#12).
 *
 * A request carries the shared secret `BYNDER_WEBHOOK_SECRET` in the
 * `X-Bynder-Webhook-Secret` header or the `secret` query parameter; with no
 * secret configured, or a wrong one, it is refused with HTTP 401 and queues
 * nothing. The body is an Amazon SNS envelope, as Bynder's webhooks send,
 * whose `Message` is JSON naming the asset, or that JSON on its own; the
 * asset's id is read from `media_id`, `mediaId` or `id`. A subscription
 * confirmation is logged, not followed, so whoever set up the webhook confirms
 * it from the log.
 */
final class WebhookController
{
    /**
     * Queue a sync of the asset a notice names.
     *
     * @param  Request  $request  The notice.
     * @param  Configuration  $configuration  The add-on's settings.
     * @return JsonResponse HTTP 202 when a sync is queued or a confirmation logged, 401 for a bad secret, 422 for a notice naming no asset.
     */
    public function __invoke(Request $request, Configuration $configuration): JsonResponse
    {
        // Refuse a request without the configured secret
        $secret = $configuration->value('webhook_secret');
        $given = $request->header('X-Bynder-Webhook-Secret') ?? $request->query('secret');
        if ($secret === null || ! is_string($given) || ! hash_equals($secret, $given)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        // Log a subscription confirmation for whoever set the webhook up, without following it
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        if (($body['Type'] ?? null) === 'SubscriptionConfirmation') {
            Log::notice('Bynder asked to confirm its webhook subscription; open the SubscribeURL to confirm it.', [
                'subscribe_url' => is_string($body['SubscribeURL'] ?? null) ? $body['SubscribeURL'] : null,
            ]);

            return response()->json(['message' => 'Subscription confirmation logged.'], 202);
        }

        // Read the asset's id from the notice, inside an SNS envelope or not
        $message = is_string($body['Message'] ?? null) ? json_decode($body['Message'], true) : $body;
        $message = is_array($message) ? $message : [];

        $id = $message['media_id'] ?? $message['mediaId'] ?? $message['id'] ?? null;
        if (! is_string($id) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) !== 1) {
            return response()->json(['message' => 'The notice names no Bynder asset.'], 422);
        }

        dispatch(new SyncAsset($id));

        return response()->json(['message' => 'Sync queued.'], 202);
    }
}
