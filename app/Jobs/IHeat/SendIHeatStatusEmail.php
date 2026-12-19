<?php

namespace App\Jobs\IHeat;

use App\Mail\IHeatStatusMail;
use App\Models\IHeat\Assessment;
use App\Services\Notifications\NotificationPreferenceService as Prefs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

/** One status email to the owner of an iHEAT assessment. A failure only affects this email. */
class SendIHeatStatusEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;
    public int $tries = 3;

    /** @param array<string,mixed> $context */
    public function __construct(public int $assessmentId, public string $stage, public string $headline, public ?string $remarks, public array $context = []) {}

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $a = Assessment::with('user', 'cycle')->find($this->assessmentId);
        $user = $a?->user;

        if (! $a || ! $user || $user->status !== 'active' || trim((string) $user->email) === '') {
            return;
        }
        if (! Prefs::shouldDeliver($user, 'iheat', 'email')) {
            return;
        }

        Mail::to($user->email)->send(new IHeatStatusMail($a, $this->stage, $this->headline, $this->remarks, $this->context));
    }

    public function failed(\Throwable $e): void
    {
        logger()->warning('SendIHeatStatusEmail: gave up', ['assessment_id' => $this->assessmentId, 'stage' => $this->stage, 'error' => $e->getMessage()]);
    }
}
