<?php

namespace App\Jobs\DocumentTracking;

use App\Models\DocumentOfficeDispatch;
use App\Models\DocumentRouting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

/**
 * Sends one Document Tracking email and records the outcome on the row it was
 * sent for (a routing step or an office dispatch), so Records can see who was
 * actually emailed and resend the ones that failed (SWR-2026-0049).
 */
class SendDocumentEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;

    public int $tries = 3;

    /** @param class-string<DocumentRouting|DocumentOfficeDispatch> $trackerClass */
    public function __construct(
        public Mailable $mailable,
        public string $to,
        public string $trackerClass,
        public int $trackerId,
    ) {
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        Mail::to($this->to)->send($this->mailable);

        $this->track(['email_status' => 'sent', 'emailed_at' => now(), 'email_error' => null]);
    }

    public function failed(\Throwable $e): void
    {
        $this->track(['email_status' => 'failed', 'email_error' => mb_substr($e->getMessage(), 0, 500)]);

        logger()->warning('DTS email gave up', [
            'tracker' => $this->trackerClass, 'id' => $this->trackerId, 'to' => $this->to, 'error' => $e->getMessage(),
        ]);
    }

    private function track(array $values): void
    {
        ($this->trackerClass)::whereKey($this->trackerId)->update($values);
    }
}
