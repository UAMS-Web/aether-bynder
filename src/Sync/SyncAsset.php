<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Sync;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Syncs the assets imported from one Bynder asset, on the queue, when Bynder
 * reports a change through the webhook (UAMS-Web/aether-bynder#12). The
 * mapping is written even when Bynder's modification date is unchanged,
 * since the notice is itself the report of a change.
 */
final class SyncAsset implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  string  $bynderId  The Bynder asset's id.
     */
    public function __construct(public readonly string $bynderId) {}

    /**
     * Sync each asset imported from the Bynder asset.
     *
     * @param  AssetSynchronizer  $synchronizer  The synchronizer.
     */
    public function handle(AssetSynchronizer $synchronizer): void
    {
        foreach (AssetSynchronizer::imported([$this->bynderId]) as $asset) {
            $synchronizer->sync($asset, true);
        }
    }
}
