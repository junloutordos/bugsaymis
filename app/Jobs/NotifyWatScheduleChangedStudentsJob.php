<?php

namespace App\Jobs;

use App\Mail\ClassRecord\WatStudentScheduleChangedMail;
use App\Models\ClassRecord\WatReview;
use App\Models\User;
use App\Services\ClassRecord\WatNotifier;
use App\Services\ClassRecord\WatReviewService;
use App\Services\ClassRecord\WatStudentScheduleService;
use App\Services\NotificationService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Tells students what moved when an Administrator re-dates a week they were already told about.
 *
 * Teachers cannot do this — a week students have been told about is signed and locked, so they use the
 * Reschedule flow, which has its own notices. The Administrator bypass is the one way to edit it, so the
 * Setup save queues this job (delayed, so a burst of saves is compared once) and it measures the week
 * against the snapshot stored when students were last told (NotifyWatApprovedStudentsJob). Several saves,
 * or an edit that was reverted, produce one accurate notice or none.
 *
 * Email and AtlasGo push. The snapshot is advanced under a row lock before anything is sent, so two
 * queued jobs can never announce the same change twice. Parents are not notified.
 */
class NotifyWatScheduleChangedStudentsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    // A retry would double-notify everyone already reached.
    public int $tries = 1;

    public function __construct(public int $reviewId)
    {
        $this->onQueue('bulk');
    }

    public function handle(WatStudentScheduleService $schedules, WatNotifier $notifier, StudentPushService $push): void
    {
        $review = null;
        $before = null;
        $after = null;

        DB::transaction(function () use ($schedules, &$review, &$before, &$after) {
            $review = WatReview::whereKey($this->reviewId)->lockForUpdate()->first();
            if (! $review || $review->students_schedule_snapshot === null || ! in_array($review->status, WatReview::LOCKED_STATUSES, true)) {
                $review = null;

                return;
            }
            $before = $review->students_schedule_snapshot;
            $after = $schedules->snapshot($review);
            if ($before !== $after) {
                $review->forceFill(['students_schedule_snapshot' => $after])->save();
            }
        });
        if (! $review || $before == $after) {
            return;
        }

        $affected = $schedules->changesByStudent($review, $before, $after);
        if ($affected->isEmpty()) {
            return;
        }

        $sectionLabel = $schedules->sectionLabel((int) $review->section_id);
        $weekRange = WatStudentScheduleService::weekRangeLabel($review->week_start);
        $coordinator = app(WatReviewService::class)->coordinatorFor((int) $review->section_id, (int) $review->school_year_id);

        $failed = 0;
        foreach ($affected as $entry) {
            $student = $entry['student'];
            $firstName = Str::title(mb_strtolower((string) ($student->firstname ?: $student->full_name)));
            $count = count($entry['changes']);

            $address = trim((string) $student->student_email);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                try {
                    Mail::to($address)->send(new WatStudentScheduleChangedMail($firstName, $sectionLabel, $weekRange, $entry['changes'], $coordinator?->name));
                } catch (\Throwable $e) {
                    $failed++;
                    logger()->warning('NotifyWatScheduleChangedStudentsJob: mail failed', ['wat_review_id' => $review->id, 'student_id' => $student->id, 'error' => $e->getMessage()]);
                }
            }

            try {
                $push->send(
                    (int) $student->id,
                    'Assessment schedule updated',
                    "{$count} ".Str::plural('change', $count)." to your assessments for {$weekRange}. Check your email for the new dates.",
                    ['type' => 'wat_schedule_changed', 'wat_review_id' => $review->id],
                );
            } catch (\Throwable $e) {
                logger()->warning('NotifyWatScheduleChangedStudentsJob: push failed', ['wat_review_id' => $review->id, 'student_id' => $student->id, 'error' => $e->getMessage()]);
            }

            if (NotifyWatApprovedStudentsJob::$pauseMicroseconds > 0) {
                usleep(NotifyWatApprovedStudentsJob::$pauseMicroseconds);
            }
        }

        $approver = $review->cid_by_id ? User::find($review->cid_by_id) : null;
        if ($approver) {
            NotificationService::notifyUser(
                $approver, 'Weekly Assessment Tracker', $notifier->label($review), 'Students told of schedule changes', $notifier->weekUrl($review),
                'Notified '.$affected->count().' '.Str::plural('student', $affected->count()).' of dates an Administrator changed after the first schedule email.'
                    .($failed ? " {$failed} emails could not be sent." : ''),
            );
        }
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('NotifyWatScheduleChangedStudentsJob: job FAILED', ['wat_review_id' => $this->reviewId, 'error' => $e->getMessage()]);
    }
}
