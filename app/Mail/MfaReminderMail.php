<?php

namespace App\Mail;

use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Sent from SendMfaReminders (already queued), so the mailable itself is not queued again. */
class MfaReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $employee) {}

    public function build()
    {
        $at = app(MfaPolicy::class)->enforceAt();

        return $this->subject('Set up two-step sign-in for Atlas')
            ->view('emails.mfa_reminder')
            ->with([
                'employee' => $this->employee,
                'dateLabel' => $at && $at->isFuture() ? $at->format('F j, Y') : null,
                'setupUrl' => route('mfa.setup'),
                'guideUrl' => route('mfa.guide'),
                'videoUrl' => config('mfa.video_url'),
            ]);
    }
}
