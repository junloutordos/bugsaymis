<?php

namespace App\Jobs;

use App\Models\Issuance;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ResendIssuanceEmails implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Only queues one SendIssuanceRecipientEmail per recipient, so this is quick.
    public int $timeout = 600;

    // Single attempt — a re-run would queue every recipient again.
    public int $tries = 1;

    public function __construct(public int $issuanceId, public array $recipientIds, public bool $force = true)
    {
        // Keep off 'default' so a large resend never blocks fast single-unit jobs.
        $this->onQueue('bulk');
    }

    public function handle(): void
    {
        $issuance = Issuance::find($this->issuanceId);

        if (! $issuance) {
            logger()->error('ResendIssuanceEmails: issuance not found', [
                'issuance_id' => $this->issuanceId,
            ]);
            return;
        }

        // force: an explicit Resend re-emails even recipients already marked sent.
        $ids = $issuance->recipients()->whereIn('id', $this->recipientIds)->pluck('id');
        foreach ($ids as $recipientId) {
            SendIssuanceRecipientEmail::dispatch($issuance->id, $recipientId, $this->force);
        }

        logger()->info('ResendIssuanceEmails: recipient emails queued', [
            'issuance_id' => $issuance->id,
            'requested'   => count($this->recipientIds),
            'queued'      => $ids->count(),
        ]);
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('ResendIssuanceEmails: job FAILED', [
            'issuance_id'   => $this->issuanceId,
            'recipient_ids' => $this->recipientIds,
            'error'         => $e->getMessage(),
            'trace'         => $e->getTraceAsString(),
        ]);
    }
}
