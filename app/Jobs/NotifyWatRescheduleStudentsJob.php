<?php

namespace App\Jobs;

use App\Mail\ClassRecord\WatStudentRescheduleMail;
use App\Models\ClassRecord\WatReschedule;
use App\Services\ClassRecord\WatRescheduleService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Tells the students on a class record's roster about a reschedule, by email and AtlasGo push:
 *
 *   requested — a teacher asked to move the date; it is not final until the coordinator approves
 *   confirmed — approved (and, for a signed week, the updated WAT is approved again): the new date stands
 *   declined  — the coordinator declined or the teacher withdrew: the original date stands
 *
 * Each phase is claimed atomically on the reschedule row, so a duplicate dispatch cannot double-notify.
 * Only schedule facts and the reason category are sent — never the teacher's free-text note.
 */
class NotifyWatRescheduleStudentsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const REQUESTED = 'requested';
    public const CONFIRMED = 'confirmed';
    public const DECLINED = 'declined';

    private const COLUMN = [
        self::REQUESTED => 'students_requested_at',
        self::CONFIRMED => 'students_confirmed_at',
        self::DECLINED => 'students_declined_at',
    ];

    public int $timeout = 600;

    // A retry would double-notify everyone already reached.
    public int $tries = 1;

    public function __construct(public int $rescheduleId, public string $phase)
    {
        $this->onQueue('bulk');
    }

    public function handle(WatRescheduleService $service, StudentPushService $push): void
    {
        $reschedule = WatReschedule::with(['assessment', 'classRecord.section', 'requestedBy:id,name'])->find($this->rescheduleId);
        $column = self::COLUMN[$this->phase] ?? null;
        if (! $reschedule || ! $column || ! $reschedule->announced || ! $reschedule->assessment) {
            return;
        }

        $expected = match ($this->phase) {
            self::REQUESTED => [WatReschedule::STATUS_PENDING, WatReschedule::STATUS_ACCEPTED, WatReschedule::STATUS_REJECTED, WatReschedule::STATUS_CANCELLED],
            self::CONFIRMED => [WatReschedule::STATUS_ACCEPTED],
            self::DECLINED => [WatReschedule::STATUS_REJECTED, WatReschedule::STATUS_CANCELLED],
        };
        if (! in_array($reschedule->status, $expected, true)) {
            return;
        }
        // "Declined" only corrects a "requested" notice that actually went out.
        if ($this->phase === self::DECLINED && ! $reschedule->students_requested_at) {
            return;
        }
        // A request that was settled before its notice ran is not worth announcing as "pending".
        if ($this->phase === self::REQUESTED && $reschedule->status !== WatReschedule::STATUS_PENDING) {
            return;
        }

        $claimed = WatReschedule::whereKey($reschedule->id)->whereNull($column)->update([$column => now()]);
        if (! $claimed) {
            return;
        }

        $record = $reschedule->classRecord;
        $section = $record?->section;
        $sectionLabel = $section ? "Grade {$section->levelid} – {$section->sectionname}" : 'Your section';
        $subject = (string) ($record?->subject_name ?? 'Subject');
        $title = (string) $reschedule->assessment->title;
        $from = $reschedule->from_date->format('l, F j');
        $to = $reschedule->to_date->format('l, F j');

        [$pushTitle, $pushBody] = match ($this->phase) {
            self::REQUESTED => ['Possible schedule change', "{$subject} — {$title}: the teacher asked to move it from {$from} to {$to}. Waiting for approval; keep {$from} until confirmed."],
            self::CONFIRMED => ['Assessment rescheduled', "{$subject} — {$title} is now on {$to} (was {$from})."],
            self::DECLINED => ['Schedule unchanged', "{$subject} — {$title} stays on {$from}. The requested move was not approved."],
        };

        foreach ($service->recipients($reschedule->assessment) as $student) {
            $address = trim((string) $student->student_email);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                try {
                    Mail::to($address)->send(new WatStudentRescheduleMail(
                        phase: $this->phase,
                        firstName: Str::title(mb_strtolower((string) ($student->firstname ?: $student->full_name))),
                        sectionLabel: $sectionLabel,
                        subjectName: $subject,
                        title: $title,
                        teacherName: $reschedule->requestedBy?->name,
                        fromLabel: $from,
                        toLabel: $to,
                        reason: $reschedule->reasonLabel(),
                    ));
                } catch (\Throwable $e) {
                    logger()->warning('NotifyWatRescheduleStudentsJob: mail failed', ['wat_reschedule_id' => $reschedule->id, 'student_id' => $student->id, 'error' => $e->getMessage()]);
                }
            }

            try {
                $push->send((int) $student->id, $pushTitle, $pushBody, ['type' => 'wat_reschedule', 'phase' => $this->phase, 'wat_reschedule_id' => $reschedule->id]);
            } catch (\Throwable $e) {
                logger()->warning('NotifyWatRescheduleStudentsJob: push failed', ['wat_reschedule_id' => $reschedule->id, 'student_id' => $student->id, 'error' => $e->getMessage()]);
            }

            if (NotifyWatApprovedStudentsJob::$pauseMicroseconds > 0) {
                usleep(NotifyWatApprovedStudentsJob::$pauseMicroseconds);
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('NotifyWatRescheduleStudentsJob: job FAILED', ['wat_reschedule_id' => $this->rescheduleId, 'phase' => $this->phase, 'error' => $e->getMessage()]);
    }
}
