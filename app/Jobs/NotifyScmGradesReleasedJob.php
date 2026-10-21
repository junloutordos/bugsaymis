<?php

namespace App\Jobs;

use App\Mail\ScmGradesReleasedMail;
use App\Models\SCM\ScmPacket;
use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\StudentDeviceToken;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Push + email every learner on a released SCM packet, and their linked parents. Sends once per release. */
class NotifyScmGradesReleasedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    // A retry would double-notify everyone already reached.
    public int $tries = 1;

    public function __construct(public int $packetId)
    {
        $this->onQueue('bulk');
    }

    public function handle(FcmService $fcm): void
    {
        $packet = ScmPacket::find($this->packetId);
        if (! $packet || ! $packet->isReleased()) {
            return;
        }

        // Claim the notification atomically so a duplicate dispatch cannot send twice.
        $claimed = ScmPacket::whereKey($packet->id)->whereNull('release_notified_at')->update(['release_notified_at' => now()]);
        if (! $claimed) {
            return;
        }

        $snapshot = is_array($packet->snapshot) ? $packet->snapshot : [];
        $studentIds = collect($snapshot['roster'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($studentIds === []) {
            return;
        }

        $quarterLabel = $snapshot['meta']['quarter_label'] ?? "Quarter {$packet->quarter}";
        $schoolYear = (string) ($snapshot['meta']['school_year'] ?? '');
        $students = Student::whereIn('id', $studentIds)->get();
        $pushData = ['type' => 'grades_released', 'quarter' => (string) $packet->quarter, 'school_year_id' => (string) $packet->school_year_id];

        foreach ($students as $student) {
            $this->guard(fn () => $this->notifyStudent($fcm, $student, $quarterLabel, $schoolYear, $pushData), $packet, "student {$student->id}");
        }

        $links = DB::table('student_parent_contact')->whereIn('student_id', $studentIds)->get(['parent_contact_id', 'student_id'])->groupBy('parent_contact_id');
        foreach (ParentContact::whereIn('id', $links->keys())->get() as $parent) {
            $names = $students->whereIn('id', $links[$parent->id]->pluck('student_id'))->map(fn ($s) => $s->full_name)->values()->all();
            $this->guard(fn () => $this->notifyParent($fcm, $parent, $names, $quarterLabel, $schoolYear, $pushData), $packet, "parent {$parent->id}");
        }
    }

    private function notifyStudent(FcmService $fcm, Student $student, string $quarterLabel, string $schoolYear, array $pushData): void
    {
        if ($token = StudentDeviceToken::forStudent((int) $student->id)) {
            $fcm->send($token, 'Grades available', "Your {$quarterLabel} grades are now available in AtlasGo.", $pushData);
        }
        if (! empty($student->student_email)) {
            Mail::to($student->student_email)->send(new ScmGradesReleasedMail($student->firstname ?: $student->full_name, false, [$student->full_name], $quarterLabel, $schoolYear));
        }
    }

    /** @param list<string> $names */
    private function notifyParent(FcmService $fcm, ParentContact $parent, array $names, string $quarterLabel, string $schoolYear, array $pushData): void
    {
        if ($parent->wantsPushNotification()) {
            $fcm->send($parent->fcm_device_token, 'Grades available', "{$quarterLabel} grades of ".implode(', ', $names).' are now available in AtlasGo.', $pushData);
        }
        if ($parent->wantsEmailNotification()) {
            Mail::to($parent->email)->send(new ScmGradesReleasedMail($parent->name ?: 'Parent/Guardian', true, $names, $quarterLabel, $schoolYear));
        }
    }

    /** One bad address or token must not stop the rest of the section being notified. */
    private function guard(callable $send, ScmPacket $packet, string $who): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            logger()->warning('NotifyScmGradesReleasedJob: send failed', ['packet_id' => $packet->id, 'recipient' => $who, 'error' => $e->getMessage()]);
        }
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('NotifyScmGradesReleasedJob: job FAILED', ['packet_id' => $this->packetId, 'error' => $e->getMessage()]);
    }
}
