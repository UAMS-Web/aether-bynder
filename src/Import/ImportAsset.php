<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Import;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * Imports a Bynder asset on the queue, so a large file does not hold up the
 * request, and records the outcome in `ImportStatuses`. It runs once, since
 * an import reports its own failure, and may take nine minutes: enough for
 * the five-minute download and the lock waits, and less than the ten minutes
 * an import's locks are held at most, so a killed run's locks expire.
 */
#[Tries(1)]
#[Timeout(540)]
final class ImportAsset implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  string  $importId  The import's id, under which its status is kept.
     * @param  string  $bynderId  The Bynder asset's id.
     */
    public function __construct(public readonly string $importId, public readonly string $bynderId) {}

    /**
     * Run the import and record its outcome.
     *
     * @param  AssetImporter  $importer  The importer.
     * @param  ImportStatuses  $statuses  The import statuses.
     */
    public function handle(AssetImporter $importer, ImportStatuses $statuses): void
    {
        $statuses->running($this->importId, $this->bynderId);

        // Report a failure the import explains as it is, and Bynder's or the settings' with a message that names no setting
        try {
            $result = $importer->import($this->bynderId);
        } catch (ImportFailed $importFailed) {
            Log::warning('Bynder import failed: '.$importFailed->getMessage());
            $statuses->failed($this->importId, $this->bynderId, $importFailed->getMessage());

            return;
        } catch (BynderRequestFailed|MissingConfiguration $exception) {
            Log::warning('Bynder import failed: '.$exception->getMessage());
            $statuses->failed($this->importId, $this->bynderId, __('Bynder could not provide this asset, so nothing was saved. The log has the details.'));

            return;
        }

        $statuses->imported($this->importId, $this->bynderId, $result);
    }

    /**
     * Record an unexpected failure without its details, which go to the log.
     *
     * @param  Throwable  $exception  What went wrong.
     */
    public function failed(Throwable $exception): void
    {
        app(ImportStatuses::class)->failed($this->importId, $this->bynderId, __('The import stopped unexpectedly. The log has the details.'));
    }
}
