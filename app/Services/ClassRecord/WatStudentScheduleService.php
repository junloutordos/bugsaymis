<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\Section;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds what each student of a section sees in the "your assessments this week" email.
 *
 * The week comes from WatRuleService::weekData() — the very dataset the Homeroom Coordinator, ACIDAA
 * and CID Chief reviewed and signed — so the email can never disagree with the approved tracker.
 * Each plotted item is then matched to the students who actually sit in that class record's roster,
 * which is what keeps a Science Core / Elective session (pooled into every homeroom of the grade)
 * from reaching students who are not enrolled in it.
 *
 * Only schedule facts are exposed (date, time, subject, title, type, graded/major, teacher) —
 * never scores, compliance figures or review internals.
 */
class WatStudentScheduleService
{
    /**
     * Students are mailed only when the CID Chief approves on or before the Monday of the week
     * (inclusive). An approval after that is too late for a "here is your week" notice.
     */
    public static function withinSendWindow(WatReview $review): bool
    {
        if (! $review->cid_at) {
            return false;
        }

        return $review->cid_at->toDateString() <= Carbon::parse($review->week_start)->toDateString();
    }

    /** "Grade 9 – Newton" */
    public function sectionLabel(int $sectionId): string
    {
        $section = Section::find($sectionId, ['levelid', 'sectionname']);

        return $section ? "Grade {$section->levelid} – {$section->sectionname}" : "Section #{$sectionId}";
    }

    /** "Oct 26 – 30, 2026" / "Oct 28 – Nov 1, 2026" / "Dec 29, 2026 – Jan 2, 2027" */
    public static function weekRangeLabel(string|Carbon $monday): string
    {
        $start = Carbon::parse($monday)->startOfWeek(Carbon::MONDAY);
        $end = $start->copy()->addDays(4);

        if ($start->year !== $end->year) {
            return $start->format('M j, Y').' – '.$end->format('M j, Y');
        }

        return $start->month === $end->month
            ? $start->format('M j').' – '.$end->format('j, Y')
            : $start->format('M j').' – '.$end->format('M j, Y');
    }

    /**
     * Per-student weekly schedule for an approved review.
     *
     * @return Collection<int, array{student: Student, days: array<int, array{date: string, label: string, items: array<int, array>}>, counts: array{total: int, graded: int, major: int}}>
     *                    only students who have at least one assessment this week, keyed by students.id
     */
    public function forReview(WatReview $review): Collection
    {
        $monday = Carbon::parse($review->week_start)->startOfWeek(Carbon::MONDAY);
        $week = WatRuleService::weekData((int) $review->section_id, (int) $review->school_year_id, $monday->toDateString());

        $items = collect($week['days'])->flatMap(fn ($day) => collect($day['items']))->values();
        if ($items->isEmpty()) {
            return collect();
        }

        $rosterByQuarter = $this->rosterByQuarter($items);

        $enrolled = StudentEnrollment::where('section_id', $review->section_id)
            ->where('school_year_id', $review->school_year_id)
            ->where('status', 'enrolled')
            ->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values();
        if ($enrolled->isEmpty()) {
            return collect();
        }

        $quarterOf = $this->quarterIdByItem($items);
        $result = collect();

        foreach (Student::whereIn('id', $enrolled)->get() as $student) {
            $schedule = $this->scheduleFor($items, $rosterByQuarter, $quarterOf, (int) $student->id, $monday);
            if ($schedule['counts']['total'] === 0) {
                continue;
            }

            $result->put((int) $student->id, ['student' => $student] + $schedule);
        }

        return $result;
    }

    /**
     * One student's approved week (what the portal and AtlasGo show) — built by exactly the same code as the
     * email, so the three can never disagree. Always five day buckets; zero counts when nothing is rostered.
     *
     * @return array{days: array<int, array{date: string, label: string, items: array<int, array>}>, counts: array{total: int, graded: int, major: int}}
     */
    public function forStudent(WatReview $review, int $studentId): array
    {
        $monday = Carbon::parse($review->week_start)->startOfWeek(Carbon::MONDAY);
        $week = WatRuleService::weekData((int) $review->section_id, (int) $review->school_year_id, $monday->toDateString());
        $items = collect($week['days'])->flatMap(fn ($day) => collect($day['items']))->values();

        return $this->scheduleFor($items, $this->rosterByQuarter($items), $this->quarterIdByItem($items), $studentId, $monday);
    }

    /**
     * The items of the week that sit in a class record the student is on the roster of, bucketed by day.
     *
     * @return array{days: array<int, array>, counts: array{total: int, graded: int, major: int}}
     */
    private function scheduleFor(Collection $items, array $rosterByQuarter, Collection $quarterOf, int $studentId, Carbon $monday): array
    {
        $mine = $items->filter(function (array $item) use ($quarterOf, $rosterByQuarter, $studentId) {
            $quarterId = $quarterOf[$item['id']] ?? null;

            return $quarterId !== null && isset($rosterByQuarter[$quarterId][$studentId]);
        });

        return [
            'days' => $this->groupByDay($mine, $monday),
            'counts' => [
                'total' => $mine->count(),
                'graded' => $mine->where('is_graded', true)->count(),
                'major' => $mine->where('is_major', true)->count(),
            ],
        ];
    }

    // ── What changed since students were told ─────────────────────────────────

    /**
     * The week's dates as students were (or are about to be) told them: one entry per assessment / ILA
     * date, keyed by its id so a re-dated row still matches itself. Dates only — titles are carried for
     * the notice, never compared.
     *
     * @return array<string, array{q: int|null, subject: string, title: string, dates: array<int, string>}>
     */
    public function snapshot(WatReview $review): array
    {
        $monday = Carbon::parse($review->week_start)->startOfWeek(Carbon::MONDAY);
        $week = WatRuleService::weekData((int) $review->section_id, (int) $review->school_year_id, $monday->toDateString());
        $items = collect($week['days'])->flatMap(fn ($day) => collect($day['items']))->values();
        $quarterOf = $this->quarterIdByItem($items);

        $snapshot = [];
        foreach ($items as $item) {
            $key = isset($item['ila_date_id']) ? 'ila:'.$item['ila_date_id'] : 'a:'.($item['assessment_id'] ?? $item['id']);
            $snapshot[$key] ??= [
                'q' => $quarterOf[$item['id']] ?? null,
                'subject' => (string) $item['subject_name'],
                'title' => (string) $item['title'],
                'dates' => [],
            ];
            $snapshot[$key]['dates'][] = (string) $item['date'];
        }
        foreach ($snapshot as &$entry) {
            $entry['dates'] = collect($entry['dates'])->unique()->sort()->values()->all();
        }
        unset($entry);

        return $snapshot;
    }

    /**
     * Per-student list of what changed between two snapshots (moved / added / removed), limited to the
     * assessments each student actually sits in. Students with nothing changed are left out.
     *
     * @return Collection<int, array{student: Student, changes: array<int, array{kind: string, subject: string, title: string, from: string|null, to: string|null}>}>
     */
    public function changesByStudent(WatReview $review, array $before, array $after): Collection
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $old = $before[$key]['dates'] ?? [];
            $new = $after[$key]['dates'] ?? [];
            if ($old === $new) {
                continue;
            }
            $meta = $after[$key] ?? $before[$key];
            $changes[] = [
                'q' => $meta['q'] ?? null,
                'kind' => ! $old ? 'added' : (! $new ? 'removed' : 'moved'),
                'subject' => $meta['subject'],
                'title' => $meta['title'],
                'from' => $old ? $this->datesLabel($old) : null,
                'to' => $new ? $this->datesLabel($new) : null,
            ];
        }
        // An assessment saved without its id comes back as a removal plus an addition: read that as a move.
        foreach ($changes as $i => $removed) {
            if ($removed['kind'] !== 'removed') {
                continue;
            }
            foreach ($changes as $j => $added) {
                if ($added['kind'] === 'added' && $added['q'] === $removed['q'] && $added['subject'] === $removed['subject'] && $added['title'] === $removed['title']) {
                    if ($removed['from'] === $added['to']) {
                        unset($changes[$j]);   // same dates under a new id: nothing moved
                    } else {
                        $changes[$j] = ['kind' => 'moved', 'from' => $removed['from']] + $added;
                    }
                    unset($changes[$i]);
                    break;
                }
            }
        }
        $changes = array_values($changes);
        if (! $changes) {
            return collect();
        }

        $rosters = ClassRecordStudent::whereIn('class_record_quarter_id', collect($changes)->pluck('q')->filter()->unique())
            ->where('is_active', true)->whereNotNull('student_id')
            ->get(['class_record_quarter_id', 'student_id'])
            ->groupBy('class_record_quarter_id')
            ->map(fn ($rows) => $rows->pluck('student_id')->map(fn ($id) => (int) $id)->flip());

        $enrolled = StudentEnrollment::where('section_id', $review->section_id)
            ->where('school_year_id', $review->school_year_id)
            ->where('status', 'enrolled')
            ->pluck('student_id')->map(fn ($id) => (int) $id)->unique();

        $result = collect();
        foreach (Student::whereIn('id', $enrolled)->get() as $student) {
            $mine = collect($changes)
                ->filter(fn (array $c) => $c['q'] !== null && isset($rosters[$c['q']][(int) $student->id]))
                ->map(fn (array $c) => collect($c)->except('q')->all())
                ->sortBy(fn (array $c) => [$c['to'] ?? $c['from'], $c['subject'], $c['title']])
                ->values()->all();
            if ($mine) {
                $result->put((int) $student->id, ['student' => $student, 'changes' => $mine]);
            }
        }

        return $result;
    }

    /** "Wed, Oct 28" or "Wed, Oct 28 & Fri, Oct 30" */
    private function datesLabel(array $dates): string
    {
        return collect($dates)->map(fn ($d) => Carbon::parse($d)->format('D, M j'))->implode(' & ');
    }

    /** Active roster membership: [class_record_quarter_id => [students.id => true]] */
    private function rosterByQuarter(Collection $items): array
    {
        $quarterIds = $this->quarterIdByItem($items)->filter()->unique()->values();
        if ($quarterIds->isEmpty()) {
            return [];
        }

        $map = [];
        ClassRecordStudent::whereIn('class_record_quarter_id', $quarterIds)
            ->where('is_active', true)->whereNotNull('student_id')
            ->get(['class_record_quarter_id', 'student_id'])
            ->each(function ($row) use (&$map) {
                $map[(int) $row->class_record_quarter_id][(int) $row->student_id] = true;
            });

        return $map;
    }

    /** item id (as used in weekData) => class_record_quarter_id */
    private function quarterIdByItem(Collection $items): Collection
    {
        $assessmentIds = $items->whereNotNull('assessment_id')->pluck('assessment_id')->unique()->values();
        $ilaIds = $items->whereNotNull('ila_date_id')->pluck('ila_date_id')->unique()->values();

        $byAssessment = $assessmentIds->isEmpty() ? collect()
            : ClassRecordAssessment::whereIn('id', $assessmentIds)->pluck('class_record_quarter_id', 'id');
        $byIla = $ilaIds->isEmpty() ? collect()
            : ClassRecordIlaDate::whereIn('id', $ilaIds)->pluck('class_record_quarter_id', 'id');

        return $items->mapWithKeys(function (array $item) use ($byAssessment, $byIla) {
            $quarterId = isset($item['ila_date_id'])
                ? $byIla[$item['ila_date_id']] ?? null
                : $byAssessment[$item['assessment_id'] ?? 0] ?? null;

            return [$item['id'] => $quarterId !== null ? (int) $quarterId : null];
        });
    }

    /** Monday–Friday buckets (empty days kept so the email always reads as a full week). */
    private function groupByDay(Collection $items, Carbon $monday): array
    {
        $days = [];
        for ($i = 0; $i < 5; $i++) {
            $date = $monday->copy()->addDays($i);
            $dayItems = $items->where('date', $date->toDateString())
                ->sortBy(fn (array $item) => ($item['time_label'] ?? '99:99').'|'.$item['subject_name'].'|'.$item['title'])
                ->map(fn (array $item) => [
                    'time' => self::timeLabel($item['time_label'] ?? null),
                    'subject' => (string) $item['subject_name'],
                    'title' => (string) $item['title'],
                    'type' => $item['type_label'] ?? null,
                    'is_graded' => (bool) $item['is_graded'],
                    'is_major' => (bool) $item['is_major'],
                    'teacher' => $item['teacher_name'] ?? null,
                ])->values()->all();

            $days[] = [
                'date' => $date->toDateString(),
                'label' => $date->format('l, F j'),
                'items' => $dayItems,
            ];
        }

        return $days;
    }

    /** "07:30:00–08:30:00" → "7:30 – 8:30 AM" (null when the period isn't scheduled). */
    public static function timeLabel(?string $label): ?string
    {
        if (! $label || ! str_contains($label, '–')) {
            return null;
        }

        try {
            [$from, $to] = array_map(fn ($t) => Carbon::parse(trim($t)), explode('–', $label, 2));
        } catch (\Throwable) {
            return null;
        }

        return $from->format('A') === $to->format('A')
            ? $from->format('g:i').' – '.$to->format('g:i A')
            : $from->format('g:i A').' – '.$to->format('g:i A');
    }
}
