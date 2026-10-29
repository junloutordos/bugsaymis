<?php

namespace App\Jobs;

use App\Models\Issuance;
use App\Services\IssuanceService;
use App\Jobs\ExtractDocumentTextJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProcessIssuanceRelease implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Job upper-bound. MUST stay below the queue connection retry_after
    // (see config/queue.php → REDIS_QUEUE_RETRY_AFTER, set to 900s) so the
    // job is never re-released to another worker mid-flight.
    public int $timeout = 600;

    // Single attempt — re-running would re-stamp the PDF and re-queue every
    // recipient email. Per-recipient retries live in SendIssuanceRecipientEmail.
    public int $tries = 1;

    // Pass the primitive ID, not the Eloquent model. This avoids the
    // SerializesModels deserialization path entirely (which previously
    // produced "__PHP_Incomplete_Class" errors during rolling deploys
    // where the old worker received a payload referencing a class it
    // had not autoloaded yet). We re-fetch fresh on handle().
    public function __construct(public int $issuanceId)
    {
        // Long-running (PDF stamp + queueing every recipient) — keep off the
        // 'default' lane so it never head-of-line-blocks fast jobs like
        // bell notifications or single-recipient sends.
        $this->onQueue('bulk');
    }

    public function handle(IssuanceService $svc): void
    {
        $issuance = Issuance::find($this->issuanceId);

        if (! $issuance) {
            logger()->error('ProcessIssuanceRelease: issuance not found', [
                'issuance_id' => $this->issuanceId,
            ]);
            return;
        }

        logger()->info('ProcessIssuanceRelease: start', [
            'issuance_id'     => $issuance->id,
            'control_number'  => $issuance->control_number,
            'has_attachment'  => (bool) $issuance->attachment_path,
        ]);

        // 1. Generate PDF (stamp QR on scan, or render content PDF)
        try {
            $path = $svc->generatePdf($issuance);
            logger()->info('ProcessIssuanceRelease: PDF generated', [
                'issuance_id' => $issuance->id,
                'path'        => $path,
            ]);
        } catch (\Throwable $e) {
            logger()->error('ProcessIssuanceRelease: PDF generation failed', [
                'issuance_id' => $issuance->id,
                'error'       => $e->getMessage(),
                'trace'       => $e->getTraceAsString(),
            ]);
        }

        // 2. Extract text for content search (async — does not block notifications)
        try {
            ExtractDocumentTextJob::dispatch('issuance', $issuance->id);
        } catch (\Throwable $e) {
            logger()->warning('ProcessIssuanceRelease: text extraction dispatch failed', [
                'issuance_id' => $issuance->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // 3. Fan out one email job per recipient (email + bell + push). Each send is
        // isolated, so one slow/failed send can no longer strand the rest of the list.
        $count = 0;
        $issuance->recipients()->pluck('id')->each(function ($recipientId) use ($issuance, &$count) {
            SendIssuanceRecipientEmail::dispatch($issuance->id, $recipientId);
            $count++;
        });

        logger()->info('ProcessIssuanceRelease: recipient emails queued', [
            'issuance_id' => $issuance->id,
            'recipients'  => $count,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('ProcessIssuanceRelease: job FAILED', [
            'issuance_id' => $this->issuanceId,
            'error'       => $e->getMessage(),
            'trace'       => $e->getTraceAsString(),
        ]);
    }
}
