<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\PersonNameFormatter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plotting Monitoring: when each teacher plotted their assessments against the Wednesday 12 NN deadline,
 * who plots in advance, who is habitually late, and whether every section they teach was plotted.
 *
 * The unit is one assessment in one implementation week (an assessment dated on several days of the same week
 * counts once, at its earliest plot time), judged against that week's deadline (WatRuleService::plottingDeadline).
 */
class WatPlottingMonitorService
{
    public const ADVANCE_DAYS = 7;          // plotted at least this many days before the deadline
    public const MIN_PLOTS = 5;             // fewer countable plots than this = not enough data for a habit label
    public const USUALLY_LATE_ABOVE = 50.0; // % late
    public const EARLY_MIN_ADVANCE = 50.0;  // % advance
    public const EARLY_MAX_LATE = 10.0;     // % late

    public const STATUS_ADVANCE = 'advance';
    public const STATUS_ON_TIME = 'on_time';
    public const STATUS_LATE = 'late';
    public const STATUS_EXCUSED = 'excused'; // administrator entry or inside a coordinator revision window

    public function __construct(private readonly PersonNameFormatter $names) {}

    // ── Period ────────────────────────────────────────────────────────────────

    /**
     * @param  array{type?:string,week?:string,month?:string,from?:string,to?:string,semester?:int}  $input
     * @return array{type:string,from:string,to:string,label:string}
     */
    public function resolvePeriod(SchoolYear $sy, array $input): array
    {
        $type = $input['type'] ?? 'week';
        $terms = AcademicTerm::where('school_year_id', $sy->id)->get(['start_date', 'end_date']);
        $yearFrom = Carbon::parse($terms->min('start_date') ?: now()->startOfYear());
        $yearTo = Carbon::parse($terms->max('end_date') ?: now()->endOfYear());

        switch ($type) {
            case 'month':
                $month = Carbon::parse(($input['month'] ?? now()->format('Y-m')).'-01');
                [$from, $to, $label] = [$month->copy()->startOfMonth(), $month->copy()->endOfMonth(), $month->format('F Y')];
                break;
            case 'range':
                $from = Carbon::parse($input['from'] ?? $yearFrom);
                $to = Carbon::parse($input['to'] ?? now());
                if ($from->gt($to)) {
                    throw ValidationException::withMessages(['from' => 'The start date must not be after the end date.']);
                }
                $label = $from->format('M d, Y').' – '.$to->format('M d, Y');
                break;
            case 'semester':
                [$from, $to, $label] = $this->semester($sy, (int) ($input['semester'] ?? 1), $yearFrom, $yearTo);
                break;
            case 'year':
                [$from, $to, $label] = [$yearFrom, $yearTo, 'Whole school year'];
                break;
            default:
                $type = 'week';
                $from = Carbon::parse($input['week'] ?? now())->startOfWeek(Carbon::MONDAY);
                $to = $from->copy()->addDays(6);
                $label = 'Week of '.$from->format('M d').' – '.$from->copy()->addDays(4)->format('M d, Y');
        }

        return ['type' => $type, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'label' => $label];
    }

    /** 1st semester = Q1+Q2, 2nd semester = Q3+Q4; missing quarter dates fall back to the term bounds. */
    private function semester(SchoolYear $sy, int $semester, Carbon $yearFrom, Carbon $yearTo): array
    {
        $q = SchoolYearQuarter::where('school_year_id', $sy->id)->get()->keyBy('quarter');
        $date = fn ($quarter, $col) => ($v = $q->get($quarter)?->{$col}) ? Carbon::parse($v) : null;

        $firstEnd = $date(2, 'end_date') ?? ($date(3, 'start_date')?->copy()->subDay()) ?? Carbon::create($yearFrom->year, 12, 31);
        if ($semester === 2) {
            $from = $date(3, 'start_date') ?? $firstEnd->copy()->addDay();

            return [$from, $date(4, 'end_date') ?? $yearTo, '2nd Semester'];
        }

        return [$date(1, 'start_date') ?? $yearFrom, $firstEnd, '1st Semester'];
    }

    // ── Scope ─────────────────────────────────────────────────────────────────

    /**
     * Section ids a coordinator may monitor, plus the pooled Science Core / Elective sections at their grades.
     * Null = unrestricted (administrator / ACIDAA).
     *
     * @param  array<int>|null  $homeroomIds
     * @return array<int>|null
     */
    public function scopeSectionIds(?array $homeroomIds, int $schoolYearId): ?array
    {
        if ($homeroomIds === null) {
            return null;
        }
        $levels = Section::whereIn('id', $homeroomIds)->pluck('levelid')->unique();
        $pooled = Section::whereIn('levelid', $levels)
            ->where(fn ($q) => $q->where('sectionname', 'like', 'SCI-%')->orWhere('sectionname', 'like', 'ELEC-%'))
            ->where(fn ($q) => $q->where('syid', $schoolYearId)->orWhere('school_year_id', $schoolYearId))
            ->pluck('id');

        return collect($homeroomIds)->merge($pooled)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    // ── Report ────────────────────────────────────────────────────────────────

    /**
     * @param  array<int>|null  $sectionIds  null = every section
     * @param  array{section_id?:int,grade?:int,teacher_id?:int}  $filters
     * @return array{period:array,kpis:array,teachers:array,early:array,late:array,trend:array,plots:Collection}
     */
    public function report(SchoolYear $sy, array $period, ?array $sectionIds, array $filters = []): array
    {
        $raw = $this->rawDates($sy->id, $period, $sectionIds, $filters);
        $reviewWindows = $this->reviewWindows($sy->id);

        $plots = $this->collapse($raw)->map(fn (array $plot) => $this->classify($plot, $reviewWindows))->values();
        $handled = $this->handledSections($sy->id, $sectionIds, $filters);

        $teachers = $this->teacherRows($plots, $raw, $handled);

        return [
            'period' => $period,
            'kpis' => $this->kpis($plots, $teachers),
            'teachers' => $teachers->values()->all(),
            'early' => $teachers->where('habit', 'consistently_early')->sortByDesc('advance_pct')->values()->all(),
            'late' => $teachers->where('habit', 'usually_late')->sortByDesc('late_pct')->values()->all(),
            'trend' => $this->trend($plots),
            'plots' => $plots,
        ];
    }

    /** Plot-by-plot rows for one teacher, newest implementation week first. */
    public function teacherPlots(Collection $plots, int $teacherId): array
    {
        return $plots->where('teacher_id', $teacherId)->sortByDesc('activity_date')->values()
            ->map(fn (array $p) => collect($p)->except(['plotted_ts', 'deadline_ts'])->all())->all();
    }

    /** @return Collection<int, object> */
    private function rawDates(int $syId, array $period, ?array $sectionIds, array $filters): Collection
    {
        return DB::table('class_record_assessment_dates as d')
            ->join('class_record_assessments as a', 'a.id', '=', 'd.class_record_assessment_id')
            ->join('class_record_quarters as q', 'q.id', '=', 'a.class_record_quarter_id')
            ->join('class_records as r', 'r.id', '=', 'q.class_record_id')
            ->join('grading_categories as c', 'c.id', '=', 'a.grading_category_id')
            ->leftJoin('sections as s', 's.id', '=', 'r.section_id')
            ->where('r.school_year_id', $syId)
            ->where('r.status', '<>', 'archived')
            ->whereNotNull('r.teacher_id')
            ->whereNotNull('d.plotted_at')
            ->whereBetween('d.activity_date', [$period['from'], $period['to']])
            ->when($sectionIds !== null, fn ($q) => $q->whereIn('r.section_id', $sectionIds))
            ->when(! empty($filters['section_id']), fn ($q) => $q->where('r.section_id', $filters['section_id']))
            ->when(! empty($filters['grade']), fn ($q) => $q->where('s.levelid', $filters['grade']))
            ->when(! empty($filters['teacher_id']), fn ($q) => $q->where('r.teacher_id', $filters['teacher_id']))
            ->get([
                'a.id as assessment_id', 'a.title', 'q.quarter', 'c.code', 'd.activity_date', 'd.plotted_at',
                'd.plotted_override', 'd.plotted_by_id',
                'r.id as record_id', 'r.teacher_id', 'r.subject_id', 'r.subject_name', 'r.section_id',
                's.sectionname', 's.levelid',
            ]);
    }

    /**
     * Collapse an assessment's several dates inside one week into a single plot at the earliest plot time.
     *
     * @return Collection<int, array>
     */
    private function collapse(Collection $raw): Collection
    {
        return $raw
            ->groupBy(fn ($r) => $r->assessment_id.'|'.WatLockService::monday($r->activity_date))
            ->map(function (Collection $rows) {
                $first = $rows->sortBy('plotted_at')->first();

                return [
                    'assessment_id' => (int) $first->assessment_id,
                    'teacher_id' => (int) $first->teacher_id,
                    'subject_id' => $first->subject_id ? (int) $first->subject_id : null,
                    'subject' => (string) $first->subject_name,
                    'section_id' => (int) $first->section_id,
                    'section' => $first->levelid ? "G{$first->levelid} {$first->sectionname}" : (string) $first->sectionname,
                    'title' => (string) $first->title,
                    'category' => (string) $first->code,
                    'quarter' => (int) $first->quarter,
                    'activity_date' => Carbon::parse($rows->min('activity_date'))->toDateString(),
                    'week_start' => WatLockService::monday($first->activity_date),
                    'plotted_ts' => Carbon::parse($first->plotted_at),
                    'override' => $first->plotted_override === null ? null : (bool) $first->plotted_override,
                    'plotted_by_id' => $first->plotted_by_id ? (int) $first->plotted_by_id : null,
                ];
            })->values();
    }

    /** Earliest coordinator comment and signing time per section-week, to recognise revision-window plots made before tracking began. */
    private function reviewWindows(int $syId): Collection
    {
        return DB::table('wat_reviews as w')
            ->join('wat_review_comments as c', 'c.wat_review_id', '=', 'w.id')
            ->where('w.school_year_id', $syId)
            ->where('c.kind', 'comment')
            ->groupBy('w.section_id', 'w.week_start', 'w.coordinator_at')
            ->get(['w.section_id', 'w.week_start', 'w.coordinator_at', DB::raw('MIN(c.created_at) as opened_at')])
            ->keyBy(fn ($r) => $r->section_id.'|'.substr((string) $r->week_start, 0, 10));
    }

    private function classify(array $plot, Collection $reviewWindows): array
    {
        $deadline = WatRuleService::plottingDeadline($plot['week_start'])->copy();
        $plotted = $plot['plotted_ts'];
        $status = null;

        if ($plot['override'] === true) {
            $status = self::STATUS_EXCUSED;
        } elseif ($plotted->gt($deadline) && $plot['override'] === null) {
            // Plotted before override tracking: a plot after the deadline but inside the coordinator's revision window is excused.
            $window = $reviewWindows->get($plot['section_id'].'|'.$plot['week_start']);
            if ($window && Carbon::parse($window->opened_at)->lte($plotted)
                && ($window->coordinator_at === null || $plotted->lte(Carbon::parse($window->coordinator_at)))) {
                $status = self::STATUS_EXCUSED;
            }
        }

        $deltaSeconds = $deadline->diffInSeconds($plotted, false); // positive = after the deadline
        $status ??= $deltaSeconds > 0
            ? self::STATUS_LATE
            : (-$deltaSeconds >= self::ADVANCE_DAYS * 86400 ? self::STATUS_ADVANCE : self::STATUS_ON_TIME);

        return $plot + [
            'plotted_at' => $plotted->toIso8601String(),
            'deadline' => $deadline->toIso8601String(),
            'deadline_ts' => $deadline,
            'status' => $status,
            'delta_hours' => (int) round($deltaSeconds / 3600),
            'tracked' => $plot['override'] !== null,
        ];
    }

    /** Sections each teacher handles per subject (non-pooled homerooms only). @return Collection<string, array> */
    private function handledSections(int $syId, ?array $sectionIds, array $filters): Collection
    {
        return DB::table('class_records as r')
            ->join('sections as s', 's.id', '=', 'r.section_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.teacher_id')
            ->where('r.school_year_id', $syId)->where('r.status', '<>', 'archived')
            ->whereNotNull('r.teacher_id')
            ->where('s.sectionname', 'not like', 'SCI-%')->where('s.sectionname', 'not like', 'ELEC-%')
            ->when($sectionIds !== null, fn ($q) => $q->whereIn('r.section_id', $sectionIds))
            ->when(! empty($filters['section_id']), fn ($q) => $q->where('r.section_id', $filters['section_id']))
            ->when(! empty($filters['grade']), fn ($q) => $q->where('s.levelid', $filters['grade']))
            ->when(! empty($filters['teacher_id']), fn ($q) => $q->where('r.teacher_id', $filters['teacher_id']))
            ->get(['r.teacher_id', 'r.subject_id', 'r.subject_name', 'r.section_id', 's.levelid', 's.sectionname', 'u.name as teacher'])
            ->groupBy(fn ($r) => $r->teacher_id.'|'.($r->subject_id ?? $r->subject_name))
            ->map(fn (Collection $rows) => [
                'teacher_id' => (int) $rows->first()->teacher_id,
                'subject' => (string) $rows->first()->subject_name,
                'subject_id' => $rows->first()->subject_id ? (int) $rows->first()->subject_id : null,
                'sections' => $rows->mapWithKeys(fn ($r) => [(int) $r->section_id => "G{$r->levelid} {$r->sectionname}"])->all(),
            ]);
    }

    /** @return Collection<int, array> */
    private function teacherRows(Collection $plots, Collection $raw, Collection $handled): Collection
    {
        $teacherIds = $plots->pluck('teacher_id')->merge($handled->pluck('teacher_id'))->unique()->values();
        $users = User::whereIn('id', $teacherIds)->get()->keyBy('id');

        $rows = $teacherIds->map(function (int $teacherId) use ($plots, $raw, $handled, $users) {
            $mine = $plots->where('teacher_id', $teacherId);
            $count = fn (string $status) => $mine->where('status', $status)->count();
            [$advance, $onTime, $late, $excused] = [
                $count(self::STATUS_ADVANCE), $count(self::STATUS_ON_TIME), $count(self::STATUS_LATE), $count(self::STATUS_EXCUSED),
            ];
            $countable = $advance + $onTime + $late;
            $pct = fn (int $n) => $countable ? round($n / $countable * 100, 1) : 0.0;
            $latePlots = $mine->where('status', self::STATUS_LATE);
            $earlyPlots = $mine->whereIn('status', [self::STATUS_ADVANCE, self::STATUS_ON_TIME]);

            $coverage = $this->coverage($teacherId, $handled, $raw);

            return [
                'teacher_id' => $teacherId,
                'name' => $users->get($teacherId) ? $this->names->formal($users->get($teacherId)) : "User #{$teacherId}",
                'total' => $mine->count(),
                'advance' => $advance, 'on_time' => $onTime, 'late' => $late, 'excused' => $excused,
                'advance_pct' => $pct($advance), 'on_time_pct' => $pct($onTime), 'late_pct' => $pct($late),
                'avg_late_hours' => $latePlots->isNotEmpty() ? (int) round($latePlots->avg('delta_hours')) : null,
                'avg_lead_days' => $earlyPlots->isNotEmpty() ? round(-$earlyPlots->avg('delta_hours') / 24, 1) : null,
                'last_plotted_at' => $mine->isNotEmpty()
                    ? Carbon::createFromTimestamp($mine->max(fn ($p) => $p['plotted_ts']->timestamp), 'Asia/Manila')->toIso8601String() : null,
                'habit' => $this->habit($countable, $pct($advance), $pct($late)),
                'coverage' => $coverage,
            ];
        });

        return $rows->sortBy([['late_pct', 'desc'], ['name', 'asc']])->values();
    }

    private function habit(int $countable, float $advancePct, float $latePct): string
    {
        if ($countable < self::MIN_PLOTS) {
            return $countable === 0 ? 'no_plots' : 'not_enough_data';
        }
        if ($latePct > self::USUALLY_LATE_ABOVE) {
            return 'usually_late';
        }
        if ($advancePct >= self::EARLY_MIN_ADVANCE && $latePct <= self::EARLY_MAX_LATE) {
            return 'consistently_early';
        }

        return $latePct > self::EARLY_MAX_LATE ? 'occasionally_late' : 'on_track';
    }

    /**
     * Did the teacher plot every section they teach? Per subject: every handled section has a plot in the period and
     * no assessment-day is missing from a sibling section (same quarter, category and date everywhere).
     */
    private function coverage(int $teacherId, Collection $handled, Collection $raw): array
    {
        $subjects = [];
        foreach ($handled->where('teacher_id', $teacherId) as $group) {
            $sectionIds = array_keys($group['sections']);
            $rows = $raw->where('teacher_id', $teacherId)->filter(
                fn ($r) => $r->subject_name === $group['subject'] && in_array((int) $r->section_id, $sectionIds, true)
            );
            $plotted = $rows->pluck('section_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $missing = collect($sectionIds)->diff($plotted)->map(fn ($id) => $group['sections'][$id])->values()->all();

            $gaps = [];
            if (count($sectionIds) > 1 && ! SiblingPlotExemption::subjectId($group['subject_id'])) {
                foreach ($rows->groupBy(fn ($r) => $r->quarter.'|'.$r->code.'|'.substr((string) $r->activity_date, 0, 10)) as $slot => $hits) {
                    $have = $hits->pluck('section_id')->map(fn ($id) => (int) $id)->unique();
                    $absent = collect($sectionIds)->diff($have);
                    if ($absent->isNotEmpty()) {
                        [, $code, $date] = explode('|', $slot);
                        $gaps[] = "\"{$hits->first()->title}\" ({$code}) on ".Carbon::parse($date)->format('M d').' missing in '
                            .$absent->map(fn ($id) => $group['sections'][$id])->implode(', ');
                    }
                }
            }

            $subjects[] = [
                'subject' => $group['subject'],
                'sections_total' => count($sectionIds),
                'sections_plotted' => count($plotted),
                'missing_sections' => $missing,
                'gap_count' => count($gaps),
                'gaps' => array_slice($gaps, 0, 5),
                'complete' => $missing === [] && $gaps === [] && count($plotted) > 0,
            ];
        }

        return [
            'subjects' => $subjects,
            'sections_total' => array_sum(array_column($subjects, 'sections_total')),
            'sections_plotted' => array_sum(array_column($subjects, 'sections_plotted')),
            'complete' => $subjects !== [] && collect($subjects)->every(fn ($s) => $s['complete']),
        ];
    }

    private function kpis(Collection $plots, Collection $teachers): array
    {
        $countable = $plots->whereIn('status', [self::STATUS_ADVANCE, self::STATUS_ON_TIME, self::STATUS_LATE]);
        $total = $countable->count();
        $pct = fn (string $status) => $total ? round($countable->where('status', $status)->count() / $total * 100, 1) : 0.0;
        $withSections = $teachers->filter(fn ($t) => $t['coverage']['sections_total'] > 0);

        return [
            'plots' => $plots->count(),
            'countable' => $total,
            'excused' => $plots->where('status', self::STATUS_EXCUSED)->count(),
            'advance_pct' => $pct(self::STATUS_ADVANCE),
            'on_time_pct' => $pct(self::STATUS_ON_TIME),
            'late_pct' => $pct(self::STATUS_LATE),
            'teachers' => $teachers->count(),
            'teachers_complete' => $withSections->filter(fn ($t) => $t['coverage']['complete'])->count(),
            'teachers_with_sections' => $withSections->count(),
            'usually_late' => $teachers->where('habit', 'usually_late')->count(),
            'consistently_early' => $teachers->where('habit', 'consistently_early')->count(),
        ];
    }

    private function trend(Collection $plots): array
    {
        return $plots->whereIn('status', [self::STATUS_ADVANCE, self::STATUS_ON_TIME, self::STATUS_LATE])
            ->groupBy(fn ($p) => substr($p['week_start'], 0, 7))
            ->sortKeys()
            ->map(fn (Collection $g, string $month) => [
                'month' => $month,
                'label' => Carbon::parse($month.'-01')->format('M Y'),
                'total' => $g->count(),
                'advance' => $g->where('status', self::STATUS_ADVANCE)->count(),
                'on_time' => $g->where('status', self::STATUS_ON_TIME)->count(),
                'late' => $g->where('status', self::STATUS_LATE)->count(),
            ])->values()->all();
    }
}
