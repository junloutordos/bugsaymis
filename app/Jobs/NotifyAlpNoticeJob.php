<?php

namespace App\Jobs;

use App\Mail\AlpNoticeMail;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpNotice;
use App\Models\Student;
use App\Models\StudentDeviceToken;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

/** Push + email every active member of the clubs an ALP notice is addressed to. Sends once per notice. */
class NotifyAlpNoticeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    // A retry would double-notify everyone already reached.
    public int $tries = 1;

    public function __construct(public int $noticeId)
    {
        $this->onQueue('bulk');
    }

    public function handle(FcmService $fcm): void
    {
        $notice = AlpNotice::with('cycles.program:id,code,name')->find($this->noticeId);
        if (! $notice || $notice->status !== 'published' || $notice->record_only) {
            return;
        }

        // Claim the notification atomically so a duplicate dispatch cannot send twice.
        if (! AlpNotice::whereKey($notice->id)->whereNull('notified_at')->update(['notified_at' => now()])) {
            return;
        }

        $studentIds = AlpMembership::whereIn('alp_program_cycle_id', $notice->cycles->pluck('id'))
            ->where('status', 'active')->pluck('student_id')->unique();

        $summary = AlpNoticeMail::summaryFor($notice);
        foreach (Student::whereIn('id', $studentIds)->get() as $student) {
            $this->guard(fn () => $this->push($fcm, $student, $summary, $notice), $notice, "push student {$student->id}");
            $this->guard(fn () => $this->email($student, $summary), $notice, "email student {$student->id}");
        }
    }

    private function push(FcmService $fcm, Student $student, array $summary, AlpNotice $notice): void
    {
        if ($token = StudentDeviceToken::forStudent((int) $student->id)) {
            $fcm->send($token, $summary['category_label'], $summary['title'], ['type' => 'alp_notice', 'notice_id' => (string) $notice->id]);
        }
    }

    private function email(Student $student, array $summary): void
    {
        if (! empty($student->student_email)) {
            Mail::to($student->student_email)->send(new AlpNoticeMail($student->firstname ?: $student->full_name, $summary));
        }
    }

    /** One bad address or token must not stop the rest of the club being notified. */
    private function guard(callable $send, AlpNotice $notice, string $who): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            logger()->warning('NotifyAlpNoticeJob: send failed', ['notice_id' => $notice->id, 'recipient' => $who, 'error' => $e->getMessage()]);
        }
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('NotifyAlpNoticeJob: job FAILED', ['notice_id' => $this->noticeId, 'error' => $e->getMessage()]);
    }
}
