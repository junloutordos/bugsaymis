<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Registrar\StudentEnrollment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What a student sees of their section's Weekly Assessment Tracker in the Student Portal and AtlasGo.
 *
 * A week is shown only once the CID Chief has approved it (or it is amended and awaiting re-signature, in
 * which case it is flagged "pending update"). The items come from WatStudentScheduleService — the same
 * builder as the approval email — so this never disagrees with what students were told, and carries
 * schedule facts only: no scores, compliance, or review internals.
 */
class StudentWeeklyAssessmentView
{
    public const STATE_APPROVED = 'approved';
    public const STATE_PENDING_UPDATE = 'pending_update';
    public const STATE_NOT_APPROVED = 'not_approved';

    public function __construct(private WatStudentScheduleService $schedules)
    {
    }

    /**
     * @param  string|null  $week  any date in the wanted week (null = this week)
     * @return array{school_year: ?string, section_label: ?string, week: array{start: string, end: string, label: string}, state: string, approved_at: ?string, counts: array, days: array, prev: ?string, next: ?string}
     *
     * @throws ModelNotFoundException when the week is not a date or lies outside the reachable range
     */
    public function forStudent(int $studentId, ?string $week = null): array
    {
        $thisMonday = Carbon::today()->startOfWeek(Carbon::MONDAY);
        $monday = $this->parseMonday($week) ?? $thisMonday;

        $schoolYear = SchoolYear::where('is_current', true)->first();
        $enrollment = $schoolYear
            ? StudentEnrollment::where('student_id', $studentId)
                ->where('school_year_id', $schoolYear->id)
                ->where('status', 'enrolled')
                ->first()
            : null;

        // Reachable weeks: from the section's earliest reviewed week (or this week) to the coming week.
        $earliest = $thisMonday->copy();
        if ($enrollment) {
            $first = WatReview::where('section_id', $enrollment->section_id)
                ->where('school_year_id', $schoolYear->id)
                ->whereIn('status', [WatReview::STATUS_APPROVED, WatReview::STATUS_AMENDED])
                ->min('week_start');
            if ($first && Carbon::parse($first)->startOfWeek(Carbon::MONDAY)->lt($earliest)) {
                $earliest = Carbon::parse($first)->startOfWeek(Carbon::MONDAY);
            }
        }
        $latest = $thisMonday->copy()->addDays(7);
        if ($monday->lt($earliest) || $monday->gt($latest)) {
            throw new ModelNotFoundException('Week out of range.');
        }

        $payload = [
            'school_year' => $schoolYear?->name,
            'section_label' => $enrollment ? $this->schedules->sectionLabel((int) $enrollment->section_id) : null,
            'week' => [
                'start' => $monday->toDateString(),
                'end' => $monday->copy()->addDays(4)->toDateString(),
                'label' => WatStudentScheduleService::weekRangeLabel($monday),
            ],
            'state' => self::STATE_NOT_APPROVED,
            'approved_at' => null,
            'counts' => ['total' => 0, 'graded' => 0, 'major' => 0],
            'days' => [],
            'prev' => $monday->copy()->subDays(7)->gte($earliest) ? $monday->copy()->subDays(7)->toDateString() : null,
            'next' => $monday->copy()->addDays(7)->lte($latest) ? $monday->copy()->addDays(7)->toDateString() : null,
        ];

        if (! $enrollment) {
            return $payload;
        }

        $review = WatReview::where('section_id', $enrollment->section_id)
            ->where('school_year_id', $schoolYear->id)
            ->whereDate('week_start', $monday->toDateString())
            ->whereIn('status', [WatReview::STATUS_APPROVED, WatReview::STATUS_AMENDED])
            ->first();
        if (! $review) {
            return $payload;
        }

        $schedule = $this->schedules->forStudent($review, $studentId);
        $pending = $review->status === WatReview::STATUS_AMENDED || $review->revision_pending_at !== null;

        return array_merge($payload, [
            'state' => $pending ? self::STATE_PENDING_UPDATE : self::STATE_APPROVED,
            'approved_at' => $review->cid_at?->toIso8601String(),
            'counts' => $schedule['counts'],
            'days' => $schedule['days'],
        ]);
    }

    private function parseMonday(?string $week): ?Carbon
    {
        if ($week === null || $week === '') {
            return null;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $week)) {
            throw new ModelNotFoundException('Bad week.');
        }
        try {
            return Carbon::createFromFormat('!Y-m-d', $week)->startOfWeek(Carbon::MONDAY);
        } catch (\Throwable) {
            throw new ModelNotFoundException('Bad week.');
        }
    }
}
