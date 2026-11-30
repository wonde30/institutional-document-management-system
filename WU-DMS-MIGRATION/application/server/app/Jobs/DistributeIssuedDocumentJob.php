<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DocumentDistribution;
use App\Services\DocumentDistributionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * DistributeIssuedDocumentJob
 *
 * Dispatched after the issuance transaction commits (DB::afterCommit).
 * Delivers one DocumentDistribution record to its recipient.
 *
 * Idempotent: if the distribution is already delivered, the job is a no-op.
 * Safe to retry: if delivery fails, the distribution status is set to 'failed';
 * re-dispatch will mark it back to 'pending' via markRetry().
 */
class DistributeIssuedDocumentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Maximum retry attempts before giving up.
     */
    public int $tries = 5;

    /**
     * Backoff in seconds between retries (exponential via array).
     */
    public array $backoff = [10, 30, 60, 120, 300];

    public function __construct(
        public readonly int $distributionId,
        public readonly int $documentVersionId,
        public readonly int $issuedByUserId,
    ) {}

    public function handle(DocumentDistributionService $service): void
    {
        $dist = DocumentDistribution::find($this->distributionId);

        if (! $dist) {
            Log::warning("DistributeIssuedDocumentJob: distribution #{$this->distributionId} not found — job discarded.");
            return;
        }

        // Idempotency: skip if already delivered
        if ($dist->isDelivered()) {
            Log::info("DistributeIssuedDocumentJob: distribution #{$this->distributionId} already delivered — no-op.");
            return;
        }

        // Safety check: ensure this is for the correct version
        if ($dist->document_version_id !== $this->documentVersionId) {
            Log::error("DistributeIssuedDocumentJob: version mismatch for dist #{$this->distributionId} — discarded.");
            return;
        }

        $service->deliverToRecipient($dist);
    }

    /**
     * Handle a failed job after all retries are exhausted.
     */
    public function failed(\Throwable $exception): void
    {
        $dist = DocumentDistribution::find($this->distributionId);
        if ($dist) {
            $dist->markFailed("All retries exhausted: " . $exception->getMessage());
        }

        Log::error("DistributeIssuedDocumentJob: permanently failed for dist #{$this->distributionId}", [
            'error' => $exception->getMessage(),
        ]);
    }
}
