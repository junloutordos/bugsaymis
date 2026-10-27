<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\WatReschedule;
use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\ClassRecord\WatNotifier;
use App\Services\ClassRecord\WatRescheduleService;
use App\Services\ClassRecord\WatReviewService;
use App\Services\ClassRecord\WatRuleService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Weekly Assessment Tracker review reminders (bell + email).
 *
 *  - Homeroom Coordinators: a section's week is waiting for their review once the Wednesday 12 NN plotting
 *    deadline has passed; it is due Thursday 5 PM, and "overdue" reminders continue until they sign it.
 *  - Teachers: while the coordinator has requested revisions on a week they teach in and not yet signed it.
 *  - Reschedules (morning runs only): a coordinator with a request waiting a day or more, or with an accepted
 *    reschedule whose updated WAT has not been generated / signed; a teacher whose request has waited a day or more.
 *  - ACIDAA: coordinator-signed weeks, due Friday 12 NN, with "overdue" after. CID Chief: signed weeks waiting a day or more.
 *
 * Meant to run weekdays in the morning, plus a last call an hour before each deadline (Thursday 16:00 for
 * coordinators and teachers, Friday 11:00 for the ACIDAA). Each person gets one digest per run (never one
 * message per section), and at most one per slot.
 */
class SendWatReviewReminders extends Command
{
    public const APPROVER_AFTER_DAYS = 1;

    protected $signature = 'wat:send-review-reminders {--force : Ignore the once-per-slot guard}';

    protected $description = 'Remind coordinators (Thursday 5PM review deadline), teachers (requested revisions), ACIDAA (Friday 12NN) and CID Chief (waiting signatures) about Weekly Assessment Trackers.';

    public function handle(WatReviewService $reviews, WatNotifier $notifier, AdvisoryScheduleScopeService $advisory): int
    {
        $sy = SchoolYear::where('is_current', true)->first();
        $term = $sy ? AcademicTerm::where('school_year_id', $sy->id)->where('is_current', true)->first() : null;
        if (! $sy || ! $term) {
            return self::SUCCESS;
        }

        // Thursday last call (16:00) is for coordinators and teachers; Friday last call (11:00) is for the ACIDAA.
        if (! $this->isLastCall() || ! now()->isFriday()) {
            $this->remindCoordinators($reviews, $notifier, $advisory, $sy, $term);
            $this->remindTeachers($reviews, $notifier, $sy);
        }
        if (! $this->isLastCall() || now()->isFriday()) {
            $this->remindApprovers($notifier);
        }
        if (! $this->isLastCall()) {
            $this->remindReschedules($notifier, app(WatRescheduleService::class), $sy);
        }

        return self::SUCCESS;
    }

    /** The Thursday 16:00 / Friday 11:00 runs: one hour before a deadline. */
    private function isLastCall(): bool
    {
        return now()->hour >= 10;
    }

    /** Once per person per slot (morning / last call) per day. */
    private function shouldSend(string $role, int $userId): bool
    {
        if ($this->option('force')) {
            return true;
        }
        $slot = $this->isLastCall() ? 'late' : 'am';

        return Cache::add("wat.remind.{$role}.{$userId}.".now()->format('Ymd').".{$slot}", 1, now()->addHours(20));
    }

    /** Weeks whose Wednesday plotting deadline has passed: the current one and the next. */
    private function activeWeeks(): array
    {
        $thisMonday = now()->startOfWeek(Carbon::MONDAY);

        return collect([$thisMonday->toDateString(), $thisMonday->copy()->addWeek()->toDateString()])
            ->filter(fn ($monday) => now()->greaterThanOrEqualTo(WatRuleService::plottingDeadline($monday)))
            ->values()->all();
    }

    private function remindCoordinators(WatReviewService $reviews, WatNotifier $notifier, AdvisoryScheduleScopeService $advisory, SchoolYear $sy, AcademicTerm $term): void
    {
        $weeks = $this->activeWeeks();
        if (! $weeks) {
            return;
        }

        $sectionIds = ClassRecord::where('school_year_id', $sy->id)->where('status', '<>', 'archived')
            ->whereNotNull('section_id')->distinct()->pluck('section_id');
        $sections = Section::whereIn('id', $sectionIds)
            ->where('sectionname', 'not like', 'SCI-%')->where('sectionname', 'not like', 'ELEC-%')
            ->where(fn ($q) => $q->where('syid', $sy->id)->orWhere('school_year_id', $sy->id))
            ->get(['id', 'levelid', 'sectionname']);
        $coordinators = $advisory->adviserUserIdsBySection($term->id, $sections->pluck('id'));

        $digests = [];   // userId => ['items' => [], 'overdue' => bool]
        foreach ($weeks as $weekStart) {
            $deadline = WatReview::coordinatorDeadline($weekStart);
            $overdue = now()->greaterThan($deadline);
            $label = Carbon::parse($weekStart)->format('M j');

            foreach ($sections as $section) {
                $coordinatorId = $coordinators->get($section->id);
                if (! $coordinatorId) {
                    continue;
                }
                $review = $reviews->find($section->id, $sy->id, $weekStart);
                if ($review && $review->isLocked()) {
                    continue;
                }
                if (! $this->hasPlottedWork($section, $sy->id, $weekStart)) {
                    continue;
                }

                $digests[$coordinatorId]['items'][] = [
                    'label' => "Grade {$section->levelid} {$section->sectionname} · week of {$label}",
                    'note' => ($overdue ? 'Overdue since ' : 'Due ').$deadline->format('D, M j').' · 5:00 PM'
                        .($review?->status === WatReview::STATUS_IN_REVIEW ? ' (revisions requested)' : ''),
                ];
                $digests[$coordinatorId]['overdue'] = ($digests[$coordinatorId]['overdue'] ?? false) || $overdue;
            }
        }

        foreach ($digests as $userId => $digest) {
            $user = User::find($userId);
            if (! $user || $user->status === 'inactive' || ! $this->shouldSend('coordinator', $userId)) {
                continue;
            }
            $n = count($digest['items']);
            $notifier->digest(
                $user,
                $digest['items'],
                $digest['overdue']
                    ? "{$n} Weekly Assessment Tracker".($n === 1 ? ' is' : 's are').' past the Thursday review deadline'
                    : "{$n} Weekly Assessment Tracker".($n === 1 ? '' : 's').' waiting for your review',
                ($digest['overdue']
                    ? 'The Thursday 5:00 PM deadline for your Homeroom Coordinator review has passed for the week(s) below.'
                    : 'Review and sign the week(s) below by Thursday 5:00 PM. Once you sign, teachers can no longer modify them and they go to the ACIDAA.'),
                route('class-records.wat.index'),
                $digest['overdue'],
            );
        }
    }

    private function hasPlottedWork(Section $section, int $schoolYearId, string $weekStart): bool
    {
        $pool = WatRuleService::poolSectionIds($section->id, (int) $section->levelid);
        $monday = Carbon::parse($weekStart);

        return WatRuleService::assessmentOccurrencesQuery($schoolYearId)
            ->whereIn('cr.section_id', $pool)
            ->whereRaw(WatRuleService::OCCURRENCE_DATE_SQL.' BETWEEN ? AND ?', [$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()])
            ->exists();
    }

    private function remindTeachers(WatReviewService $reviews, WatNotifier $notifier, SchoolYear $sy): void
    {
        $digests = [];   // userId => items
        $thisMonday = now()->startOfWeek(Carbon::MONDAY)->toDateString();

        foreach (WatReview::where('school_year_id', $sy->id)->where('status', WatReview::STATUS_IN_REVIEW)
            ->whereDate('week_start', '>=', $thisMonday)->get() as $review) {
            $deadline = WatReview::coordinatorDeadline($review->week_start);
            foreach ($reviews->teachers($review->section_id, $sy->id, $review->week_start->toDateString()) as $teacher) {
                $digests[$teacher->id][] = [
                    'label' => $notifier->label($review),
                    'note' => 'Revisions requested — update your entries before the coordinator signs (due '.$deadline->format('D, M j').' 5:00 PM)',
                ];
            }
        }

        foreach ($digests as $userId => $items) {
            $user = User::find($userId);
            if (! $user || $user->status === 'inactive' || ! $this->shouldSend('teacher', $userId)) {
                continue;
            }
            $n = count($items);
            $notifier->digest(
                $user,
                $items,
                "{$n} Weekly Assessment Tracker".($n === 1 ? '' : 's').' with requested revisions',
                'Your Homeroom Coordinator asked for changes on the week(s) below. You can change dates and update entries until they mark it reviewed.',
                route('class-records.wat.index'),
                false,
            );
        }
    }

    /** How long a reschedule request or an unsigned revision may wait before the person who must act is nudged. */
    public const RESCHEDULE_AFTER_DAYS = 1;

    private function remindReschedules(WatNotifier $notifier, WatRescheduleService $reschedules, SchoolYear $sy): void
    {
        $cutoff = now()->subDays(self::RESCHEDULE_AFTER_DAYS);
        $coordinators = [];   // userId => items
        $teachers = [];       // userId => items

        $pending = WatReschedule::with(['assessment:id,title', 'classRecord:id,subject_name'])
            ->where('school_year_id', $sy->id)->where('status', WatReschedule::STATUS_PENDING)
            ->where('created_at', '<=', $cutoff)->get();
        foreach ($pending as $r) {
            $days = (int) $r->created_at->diffInDays(now());
            $label = 'Reschedule — '.($r->classRecord?->subject_name ?? 'Subject').' — '.($r->assessment?->title ?? 'Assessment');
            $move = $r->from_date->format('M j').' → '.$r->to_date->format('M j');
            foreach ($reschedules->coordinators($r) as $row) {
                $coordinators[$row['user']->id][] = ['label' => $label, 'note' => "Request waiting {$days} day".($days === 1 ? '' : 's')." · {$move}"];
            }
            $teachers[$r->requested_by_id][] = ['label' => $label, 'note' => "Still waiting for the Homeroom Coordinator ({$days} day".($days === 1 ? '' : 's')." · {$move})"];
        }

        // Accepted reschedules whose week still needs the coordinator: not yet regenerated, or regenerated and unsigned.
        foreach (WatReview::where('school_year_id', $sy->id)
            ->where(fn ($q) => $q->whereNotNull('revision_pending_at')->orWhere('status', WatReview::STATUS_AMENDED))
            ->where('updated_at', '<=', $cutoff)->get() as $review) {
            if (! $review->coordinator_user_id) {
                continue;
            }
            $coordinators[$review->coordinator_user_id][] = [
                'label' => $notifier->label($review),
                'note' => $review->status === WatReview::STATUS_AMENDED ? 'Updated WAT generated — waiting for your signature' : 'Reschedule accepted — generate and sign the updated WAT',
            ];
        }

        foreach ([[$coordinators, 'reschedule-coordinator', true], [$teachers, 'reschedule-teacher', false]] as [$digests, $role, $isCoordinator]) {
            foreach ($digests as $userId => $items) {
                $user = User::find($userId);
                if (! $user || $user->status === 'inactive' || ! $this->shouldSend($role, (int) $userId)) {
                    continue;
                }
                $n = count($items);
                $notifier->digest(
                    $user,
                    $items,
                    $isCoordinator
                        ? "{$n} reschedule item".($n === 1 ? '' : 's').' waiting for you'
                        : "{$n} of your reschedule request".($n === 1 ? ' is' : 's are').' still waiting',
                    $isCoordinator
                        ? 'Accept or decline pending reschedule requests, and generate and sign the updated WAT after an accepted one. Students were told the move is pending.'
                        : 'Your Homeroom Coordinator has not decided on the request(s) below yet. Students were told the move is pending approval.',
                    route('class-records.wat.index'),
                    false,
                );
            }
        }
    }

    private function remindApprovers(WatNotifier $notifier): void
    {
        $digests = [];   // userId => ['items' => [], 'overdue' => bool]
        foreach (WatReview::awaitingApproval()->get() as $review) {
            if ($review->status === WatReview::STATUS_COORDINATOR_REVIEWED) {
                // ACIDAA stage: judged against the Friday 12 NN deadline, from the moment the coordinator signs.
                $deadline = WatReview::acidaaDeadline($review->week_start);
                $overdue = now()->greaterThan($deadline);
                $note = ($overdue ? 'Overdue since ' : 'Due ').$deadline->format('D, M j').' · 12:00 NN';
            } else {
                $since = $review->acidaa_at ?? $review->coordinator_at;
                if (! $since || $since->gt(now()->subDays(self::APPROVER_AFTER_DAYS))) {
                    continue;
                }
                $days = (int) $since->diffInDays(now());
                $overdue = false;
                $note = "waiting {$days} day".($days === 1 ? '' : 's');
            }
            foreach ($notifier->nextApprovers($review) as $approver) {
                $digests[$approver->id]['items'][] = ['label' => $notifier->label($review), 'note' => $note];
                $digests[$approver->id]['overdue'] = ($digests[$approver->id]['overdue'] ?? false) || $overdue;
            }
        }

        foreach ($digests as $userId => $digest) {
            $user = User::find($userId);
            if (! $user || $user->status === 'inactive' || ! $this->shouldSend('approver', $userId)) {
                continue;
            }
            $n = count($digest['items']);
            $notifier->digest(
                $user,
                $digest['items'],
                "{$n} Weekly Assessment Tracker".($n === 1 ? '' : 's').($digest['overdue'] ? ' past the review deadline' : ' waiting for your signature'),
                'Open the Approvals Inbox to review and sign — you can approve several at once with a single PIN.'
                    .($digest['overdue'] ? ' Past the ACIDAA deadline (Friday 12:00 NN), only an Administrator can still sign.' : ''),
                route('approvals.inbox'),
                $digest['overdue'],
            );
        }
    }
}
