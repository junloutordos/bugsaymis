<?php

namespace App\Jobs;

use App\Mail\CorrespondenceNoticeMail;
use App\Models\Correspondence\CorrespondenceRecipient;
use App\Models\User;
use App\Services\Correspondence\CorrespondenceService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

/**
 * Emails ONE parent/guardian a content-free notice with their personal secure link.
 * A fresh token is minted at send time (so Resend simply re-dispatches this job and
 * the previous link stops working). Per-recipient, so one bad address can't block the rest.
 */
class SendCorrespondenceNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;
    public int $tries = 3;

    public function __construct(public int $recipientId, public bool $force = false)
    {
        $this->onQueue('bulk');
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(CorrespondenceService $svc): void
    {
        $recipient = CorrespondenceRecipient::with('correspondence')->find($this->recipientId);
        if (! $recipient || $recipient->correspondence?->status !== 'released') {
            return;
        }

        // A retry or double dispatch must never email a recipient who already got it.
        if (! $this->force && $recipient->email_status === 'sent') {
            return;
        }

        $token = CorrespondenceRecipient::newToken();

        CorrespondenceRecipient::withoutEvents(fn () => $recipient->update([
            'token_hash' => CorrespondenceRecipient::hashToken($token),
            'expires_at' => now()->addDays(CorrespondenceRecipient::LINK_LIFETIME_DAYS),
            'revoked_at' => null,
        ]));

        try {
            Mail::to($recipient->email)->send(new CorrespondenceNoticeMail(
                $recipient->correspondence,
                route('correspondence.public.show', $token),
                $recipient->expires_at,
            ));
        } catch (\Throwable $e) {
            CorrespondenceRecipient::withoutEvents(fn () => $recipient->update(['email_status' => 'failed', 'email_error' => $e->getMessage()]));
            $svc->log($recipient->correspondence_id, 'email_failed', null, $recipient->id, ['error' => substr($e->getMessage(), 0, 200)]);
            throw $e;
        }

        CorrespondenceRecipient::withoutEvents(fn () => $recipient->update(['email_status' => 'sent', 'emailed_at' => now(), 'email_error' => null]));
        $svc->log($recipient->correspondence_id, 'email_sent', null, $recipient->id, ['to' => CorrespondenceRecipient::maskEmail($recipient->email)]);
    }

    /** After the last retry: tell RMU the notice never reached this parent/guardian. */
    public function failed(\Throwable $e): void
    {
        $recipient = CorrespondenceRecipient::with('correspondence')->find($this->recipientId);
        if (! $recipient || ! $recipient->correspondence) {
            return;
        }

        $c = $recipient->correspondence;

        try {
            User::havingPermission('rmu.correspondences.send')->where('status', '<>', 'inactive')->get()->each(
                fn (User $u) => NotificationService::notifyUser(
                    $u,
                    'RMU Correspondence',
                    $c->reference_no,
                    'Notice email could not be delivered',
                    route('correspondences.show', $c->id),
                    "Check the {$recipient->relationship}'s email address, correct it if needed, then resend.",
                )
            );
        } catch (\Throwable $notifyError) {
            logger()->warning('Correspondence: failure alert could not be sent', ['id' => $c->id, 'error' => $notifyError->getMessage()]);
        }
    }
}
