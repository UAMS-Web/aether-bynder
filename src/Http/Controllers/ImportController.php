<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Assets\AssetContainer;
use Statamic\Facades\AssetContainer as AssetContainers;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\Bynder\Configuration;
use UAMSWeb\Aether\Bynder\Import\ImportAsset;
use UAMSWeb\Aether\Bynder\Import\ImportStatuses;

/**
 * Starts a queued import of a Bynder asset and reports its status
 * (UAMS-Web/aether-bynder#7).
 *
 * Both are routes of the Bynder utility, so Statamic requires the
 * `access bynder utility` permission for them; starting one also requires
 * permission to upload to the configured container.
 */
final class ImportController extends CpController
{
    /**
     * Queue an import of a Bynder asset.
     *
     * @param  Request  $request  The request, with the Bynder id as `id`.
     * @param  Configuration  $configuration  The add-on's settings.
     * @param  ImportStatuses  $statuses  The import statuses.
     * @return JsonResponse The import's id and status URL with HTTP 202, or a message with HTTP 422.
     */
    public function store(Request $request, Configuration $configuration, ImportStatuses $statuses): JsonResponse
    {
        // Accept one Bynder id, which Laravel's middleware has trimmed
        $request->validate(['id' => ['required', 'string', 'max:255']]);
        $bynderId = $request->string('id')->toString();

        // Import only into a container that exists, and that the user may upload to
        $handle = $configuration->value('container');
        $container = $handle === null ? null : AssetContainers::find($handle);
        if (! $container instanceof AssetContainer) {
            return response()->json(['message' => __('No asset container is set up for Bynder imports.')], 422);
        }

        $this->authorize('store', [AssetContract::class, $container]);

        // Record the import as queued, then queue it
        $importId = (string) Str::uuid();
        $statuses->queued($importId, $bynderId);
        dispatch(new ImportAsset($importId, $bynderId));

        return response()->json([
            'id' => $importId,
            'status' => cp_route('utilities.bynder.imports.show', ['import' => $importId]),
        ], 202);
    }

    /**
     * Report an import's status.
     *
     * @param  ImportStatuses  $statuses  The import statuses.
     * @param  string  $import  The import's id.
     * @return JsonResponse The status, or HTTP 404 when none is kept.
     */
    public function show(ImportStatuses $statuses, string $import): JsonResponse
    {
        $status = $statuses->get($import);
        if ($status === null) {
            return response()->json(['message' => __('No import with this id is known.')], 404);
        }

        return response()->json($status);
    }
}
