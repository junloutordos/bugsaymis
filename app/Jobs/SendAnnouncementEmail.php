<?php

namespace App\Jobs;

use App\Models\Administration\Announcement;
use App\Models\Administration\AnnouncementRecipient;
use App\Services\AnnouncementDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One announcement email for ONE recipient — a slow or failed send only affects its own row. */
class SendAnnouncementEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;
    public int $tries = 3;

    // $force = deliberate "Resend": email again even if already marked sent.
    public function __construct(
        public int $announcementId,
        public int $recipientId,
        public bool $force = false,
    ) {
        $this->onQueue('bulk');
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(AnnouncementDelivery $delivery): void
    {
        $announcement = Announcement::with('createdBy:id,name')->find($this->announcementId);
        $recipient = AnnouncementRecipient::where('announcement_id', $this->announcementId)->find($this->recipientId);

        if (! $announcement || ! $recipient || ! $announcement->isPublished()) {
            return;
        }

        // A retry (or double dispatch) must never re-email someone who already got it.
        if (! $this->force && $recipient->email_status === 'sent') {
            return;
        }

        if ($delivery->deliver($recipient, $announcement) === 'failed') {
            throw new \RuntimeException('Announcement email failed: ' . ($recipient->fresh()->email_error ?? 'unknown error'));
        }
    }

    public function failed(\Throwable $e): void
    {
        logger()->warning('SendAnnouncementEmail: gave up', [
            'announcement_id' => $this->announcementId,
            'recipient_id'    => $this->recipientId,
            'error'           => $e->getMessage(),
        ]);
    }
}
