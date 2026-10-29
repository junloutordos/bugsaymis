<?php

namespace App\Jobs;

use App\Models\Issuance;
use App\Models\IssuanceRecipient;
use App\Services\IssuanceService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One issuance email (+ bell/push for staff) for ONE recipient.
 *
 * Replaces the per-recipient loops that used to live inside
 * ProcessIssuanceRelease / ResendIssuanceEmails / NotifyAddedIssuanceRecipients.
 * A slow Gmail send used to run the whole loop into its 600s timeout and leave
 * every remaining recipient 'pending' with no retry; now a slow or failed send
 * only affects its own recipient.
 */
class SendIssuanceRecipientEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Well under the bulk worker --timeout (700s) and queue retry_after (900s).
    public int $timeout = 120;

    public int $tries = 3;

    // Primitive IDs, not models — see ProcessIssuanceRelease for why.
    // $force = deliberate "Resend": email again even if already marked sent.
    public function __construct(
        public int $issuanceId,
        public int $recipientId,
        public bool $force = false,
    ) {
        $this->onQueue('bulk');
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(IssuanceService $svc): void
    {
        $issuance  = Issuance::find($this->issuanceId);
        $recipient = IssuanceRecipient::with(['user', 'student'])
            ->where('issuance_id', $this->issuanceId)
            ->find($this->recipientId);

        if (! $issuance || ! $recipient) {
            return;
        }

        // A retry (or a double dispatch) must never re-email someone who already got it.
        if (! $this->force && $recipient->email_status === 'sent') {
            return;
        }

        $status = $svc->deliverRecipientEmail($recipient, $issuance);

        if ($status === 'failed') {
            // Row already carries email_status=failed + email_error. Throwing hands the
            // job back to the queue for the next backoff; after the last try failed() runs.
            throw new \RuntimeException('Issuance email failed: ' . ($recipient->fresh()->email_error ?? 'unknown error'));
        }

        if ($status === 'sent' && ! $recipient->student_id && $recipient->user) {
            try {
                NotificationService::notifyUser(
                    $recipient->user,
                    'Issuance',
                    $issuance->display_number,
                    ($issuance->isSupplement() ? $issuance->document_kind_label : $issuance->type_label) . ": {$issuance->title}",
                    route('issuances.show', $issuance->id),
                );
            } catch (\Throwable $e) {
                logger()->warning('SendIssuanceRecipientEmail: bell/push failed', [
                    'issuance_id'  => $issuance->id,
                    'recipient_id' => $recipient->id,
                    'error'        => $e->getMessage(),
                ]);
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        // deliverRecipientEmail already logged the SMTP error and set email_status=failed.
        // A crash/timeout before that leaves the row 'pending', which the Resend Unsent action covers.
        logger()->warning('SendIssuanceRecipientEmail: gave up', [
            'issuance_id'  => $this->issuanceId,
            'recipient_id' => $this->recipientId,
            'error'        => $e->getMessage(),
        ]);
    }
}
