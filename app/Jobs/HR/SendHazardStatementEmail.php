<?php

namespace App\Jobs\HR;

use App\Mail\HazardStatementMail;
use App\Models\HR\HazardEmployeeStatement;
use App\Services\Notifications\NotificationPreferenceService as Prefs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

/** One Hazard Pay statement email for ONE employee — a failure only affects that statement. */
class SendHazardStatementEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;
    public int $tries = 3;

    public function __construct(public int $statementId, public bool $force = false)
    {
        $this->onQueue('bulk');
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $statement = HazardEmployeeStatement::with(['user', 'review'])->find($this->statementId);
        $user = $statement?->user;

        if (! $statement || ! $user || $user->status !== 'active' || trim((string) $user->email) === '') {
            return;
        }
        // A retry (or double dispatch) must never re-email someone who already got it.
        if (! $this->force && $statement->email_status === 'sent') {
            return;
        }
        if (! Prefs::shouldDeliver($user, 'hazard', 'email')) {
            $statement->update(['email_status' => null]);

            return;
        }

        try {
            Mail::to($user->email)->send(new HazardStatementMail($statement, $user->name));
        } catch (\Throwable $e) {
            $statement->update(['email_status' => 'failed', 'email_error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }

        $statement->update(['email_status' => 'sent', 'email_error' => null]);
    }

    public function failed(\Throwable $e): void
    {
        logger()->warning('SendHazardStatementEmail: gave up', ['statement_id' => $this->statementId, 'error' => $e->getMessage()]);
    }
}
