<?php

namespace App\Jobs;

use App\Mail\ClassRecord\WatStudentScheduleMail;
use App\Models\ClassRecord\WatReview;
use App\Models\User;
use App\Services\ClassRecord\WatNotifier;
use App\Services\ClassRecord\WatReviewService;
use App\Services\ClassRecord\WatStudentScheduleService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Emails every student of a section their own assessment schedule for the week, right after the CID
 * Chief approves that section's Weekly Assessment Tracker.
 *
 * - Students only, email only. Sent when the approval lands on or before the Monday of the week.
 * - One email per student, listing only the assessments of class records the student sits in.
 * - Sends once: the claim is atomic (recorded per review cycle), so a duplicate dispatch cannot double-mail.
 *   A week returned before approval is simply mailed once, when it is finally approved.
 * - Loops over a whole section (and many sections on a bulk approval), so it runs on the bulk queue.
 */
class NotifyWatApprovedStudentsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    // A retry would double-mail everyone already reached.
    public int $tries = 1;

    /** Pause between messages so a bulk approval doesn't hammer the SMTP relay. Tests set this to 0. */
    public static int $pauseMicroseconds = 200_000;

    public function __construct(public int $reviewId, public int $cycle)
    {
        $this->onQueue('bulk');
    }

    public function handle(WatStudentScheduleService $schedules, WatNotifier $notifier): void
    {
        $review = WatReview::find($this->reviewId);
        if (! $review || $review->status !== WatReview::STATUS_APPROVED || (int) $review->cycle !== $this->cycle) {
            return;
        }

        // A regenerated (amended) WAT never re-mails the whole week: students already got the schedule and
        // heard about each move through the reschedule notices.
        if ((int) $review->revision_no > 0) {
            return;
        }

        $approver = $review->cid_by_id ? User::find($review->cid_by_id) : null;

        if (! WatStudentScheduleService::withinSendWindow($review)) {
            $this->tellApprover($notifier, $review, $approver, 'Students were not emailed',
                'Approved after Monday of the week ('.Carbon::parse($review->week_start)->format('M j').'), so the schedule was not sent to students.');

            return;
        }

        // Claim this cycle atomically so a duplicate dispatch cannot send twice.
        $claimed = WatReview::whereKey($review->id)
            ->where('status', WatReview::STATUS_APPROVED)
            ->where(fn ($q) => $q->whereNull('students_notified_cycle')->orWhere('students_notified_cycle', '<', $this->cycle))
            ->update([
                'students_notified_cycle' => $this->cycle,
                'students_notified_at' => now(),
                // The baseline a later "what changed" notice is measured against.
                'students_schedule_snapshot' => json_encode($schedules->snapshot($review)),
            ]);
        if (! $claimed) {
            return;
        }

        $sectionLabel = $schedules->sectionLabel((int) $review->section_id);
        $weekRange = WatStudentScheduleService::weekRangeLabel($review->week_start);
        $schoolYear = (string) \App\Models\FacultyLoading\SchoolYear::whereKey($review->school_year_id)->value('name');
        $coordinator = app(WatReviewService::class)->coordinatorFor((int) $review->section_id, (int) $review->school_year_id);

        $sent = 0;
        $noEmail = 0;
        $failed = 0;
        foreach ($schedules->forReview($review) as $entry) {
            $student = $entry['student'];
            $address = trim((string) $student->student_email);
            if ($address === '' || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $noEmail++;

                continue;
            }

            try {
                Mail::to($address)->send(new WatStudentScheduleMail(
                    firstName: Str::title(mb_strtolower((string) ($student->firstname ?: $student->full_name))),
                    sectionLabel: $sectionLabel,
                    weekRange: $weekRange,
                    schoolYear: $schoolYear,
                    days: $entry['days'],
                    counts: $entry['counts'],
                    coordinatorName: $coordinator?->name,
                ));
                $sent++;
            } catch (\Throwable $e) {
                // One bad address must not stop the rest of the section being notified.
                $failed++;
                logger()->warning('NotifyWatApprovedStudentsJob: send failed', ['wat_review_id' => $review->id, 'student_id' => $student->id, 'error' => $e->getMessage()]);
            }

            if (static::$pauseMicroseconds > 0) {
                usleep(static::$pauseMicroseconds);
            }
        }

        $summary = "Emailed {$sent} ".Str::plural('student', $sent).'.'
            .($noEmail ? " {$noEmail} without an email address." : '')
            .($failed ? " {$failed} could not be sent." : '');
        $this->tellApprover($notifier, $review, $approver, 'Students emailed their schedule', $summary);
    }

    private function tellApprover(WatNotifier $notifier, WatReview $review, ?User $approver, string $status, string $remarks): void
    {
        if ($approver) {
            NotificationService::notifyUser($approver, 'Weekly Assessment Tracker', $notifier->label($review), $status, $notifier->weekUrl($review), $remarks);
        }
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('NotifyWatApprovedStudentsJob: job FAILED', ['wat_review_id' => $this->reviewId, 'error' => $e->getMessage()]);
    }
}
