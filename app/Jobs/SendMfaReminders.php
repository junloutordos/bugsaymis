<?php

namespace App\Jobs;

use App\Mail\MfaReminderMail;
use App\Models\User;
use App\Services\Mfa\MfaReminderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

/** Sends MFA reminders to one chunk (<= 50) of employees; re-checks eligibility at send time. */
class SendMfaReminders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @param array<int,int> $userIds */
    public function __construct(public array $userIds)
    {
        // Large fan-out: never share the default queue.
        $this->onQueue('bulk');
    }

    public function handle(MfaReminderService $service): void
    {
        foreach ($service->eligible()->whereIn('id', $this->userIds)->get() as $user) {
            try {
                Mail::to($user->email)->send(new MfaReminderMail($user));
                User::whereKey($user->id)->update(['mfa_last_reminded_at' => now()]);
            } catch (\Throwable $e) {
                \Log::warning("MFA reminder to user {$user->id} failed: ".$e->getMessage());
            }
        }
    }
}
