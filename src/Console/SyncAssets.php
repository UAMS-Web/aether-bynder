<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UAMSWeb\Aether\Bynder\MissingConfiguration;
use UAMSWeb\Aether\Bynder\Sync\AssetSynchronizer;

/**
 * Brings imported assets up to date with Bynder (UAMS-Web/aether-bynder#12):
 * each asset whose Bynder record changed since its last sync has its mapping
 * written again, and one Bynder withdrew or archived is recorded as such and
 * never deleted. Running it again over unchanged assets writes nothing. The
 * scheduler runs it on `aether-bynder.sync_schedule`.
 */
#[Description('Sync imported Bynder assets whose Bynder record changed since their last sync')]
#[Signature('aether-bynder:sync {--id=* : Sync only the assets imported from these Bynder ids} {--force : Write the mapping even when Bynder reports no change}')]
final class SyncAssets extends Command
{
    /**
     * Sync the imported assets.
     *
     * @param  AssetSynchronizer  $synchronizer  The synchronizer.
     * @return int `SUCCESS`, or `FAILURE` when the connection is not configured or an asset failed to sync.
     */
    public function handle(AssetSynchronizer $synchronizer): int
    {
        // Read the ids to limit the run to, ignoring blanks
        $option = $this->option('id');
        $ids = [];
        foreach (is_array($option) ? $option : [] as $id) {
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        // Sync each asset, counting the results
        $counts = array_fill_keys(AssetSynchronizer::RESULTS, 0);
        try {
            foreach (AssetSynchronizer::imported($ids) as $asset) {
                $counts[$synchronizer->sync($asset, $this->option('force') === true)]++;
            }
        } catch (MissingConfiguration $missingConfiguration) {
            $this->components->error($missingConfiguration->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Synced %d imported assets: %d updated, %d with a new file, %d unchanged, %d withdrawn, %d archived, %d failed.',
            array_sum($counts),
            $counts['updated'],
            $counts['replaced'],
            $counts['unchanged'],
            $counts['withdrawn'],
            $counts['archived'],
            $counts['failed'],
        ));

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
