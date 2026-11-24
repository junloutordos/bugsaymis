<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\PersonNameFormatter;
use App\Services\SCM\Documents\AttendanceDocuments;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use DomainException;

class ScmDataCollector
{
    private const QUARTER_LABELS = [1 => 'First Quarter', 2 => 'Second Quarter', 3 => 'Third Quarter', 4 => 'Fourth Quarter'];

    public function __construct(
        private RosterService $roster,
        private AdvisoryScheduleScopeService $scope,
        private PersonNameFormatter $names,
        private ScmGradeSource $grades,
        private ScmAttendanceSource $attendance,
        private ScmDisciplineSource $discipline,
        private ScmGuidanceSource $guidance,
        private ScmComputeService $compute,
        private ScmOverrideService $overrides,
    ) {
    }

    public function collect(ScmPacket $packet): array
    {
        $section = Section::findOrFail($packet->section_id);
        $schoolYear = SchoolYear::findOrFail($packet->school_year_id);
        $window = SchoolYearQuarter::where('school_year_id', $schoolYear->id)->where('quarter', $packet->quarter)->first();
        if (! $window || ! $window->start_date || ! $window->end_date) {
            throw new DomainException("Quarter {$packet->quarter} of {$schoolYear->name} has no start/end dates. Set them in the quarter calendar first.");
        }
        $start = $window->start_date->toDateString();
        $end = $window->end_date->toDateString();

        $group = $this->resolveGroup($section, $schoolYear->id);
        $items = $group->items;
        $rules = ScmRules::forSchoolYear($schoolYear->id);

        // Standing, the unexcused-points total and the Director's List attendance cap are school-year-to-date
        // (the SoUACT sheet totals Jul–May); every other attendance document stays on the quarter's months.
        $yearStart = SchoolYearQuarter::where('school_year_id', $schoolYear->id)->whereNotNull('start_date')->min('start_date');
        $ytdFrom = ($yearStart && $yearStart < $start) ? Carbon::parse($yearStart) : $window->start_date->copy();
        $months = $this->monthList($window->start_date, $window->end_date);
        $ytdMonths = $this->monthList($ytdFrom, $window->end_date);

        $roster = $this->roster->studentsForSection($section->id, $schoolYear->id);
        $ids = $roster->pluck('id')->map(fn ($i) => (int) $i)->all();
        $gradeMap = $this->grades->forSection($section->id, $schoolYear->id, $packet->quarter, $items, $ids);
        $attendanceMap = $this->attendance->forSection($section->id, $ids, $ytdFrom->toDateString(), $end);
        [$attendanceMap, $attendanceAdjustments] = $this->overrides->applyAttendance(
            $attendanceMap, $section->id, $schoolYear->id, $ids, array_column($ytdMonths, 'key'),
        );
        $quarterKeys = array_flip(array_column($months, 'key'));
        $caseMap = $this->discipline->casesFor($ids, $start, $end);
        $contextMap = $this->discipline->contextCounts($ids, $start, $end);
        [$caseMap, $contextMap, $caseAdjustments] = $this->overrides->mergeCases(
            $caseMap, $contextMap, $section->id, $schoolYear->id, $ids, $start, $end,
        );
        $guidanceMap = $this->guidance->forStudents($ids, $start, $end);
        $scholarOverrides = $this->overrides->scholarOverrides($schoolYear->id, $ids);
        $profileAdjustments = [];

        // A slot is "compliance" for the whole section when any student's record for it is compliance-graded.
        $complianceLabels = [];
        foreach ($gradeMap as $byLabel) {
            foreach ($byLabel as $label => $entry) {
                $entry['compliance'] && $complianceLabels[$label] = true;
            }
        }

        $students = [];
        foreach ($roster as $st) {
            $sid = (int) $st->id;
            $systemScholar = $this->scholar($st->schocat);
            $scholar = isset($scholarOverrides[$sid]) ? $scholarOverrides[$sid]['value'] : $systemScholar;
            if (isset($scholarOverrides[$sid])) {
                $profileAdjustments[] = [
                    'student_id' => $sid, 'field' => 'scholar', 'system' => $systemScholar ?? 'None',
                    'value' => $scholar ?? 'None', 'reason' => $scholarOverrides[$sid]['reason'],
                ];
            }
            $grades = [];
            $gwaGrades = $gwaWeights = $smctGrades = $smctWeights = [];
            foreach ($items as $item) {
                $isCompliance = isset($complianceLabels[$item->label]);
                $entry = $gradeMap[$sid][$item->label] ?? ['grade' => null, 'subject' => null, 'compliance' => $isCompliance, 'class_record_id' => null];
                $entry['compliance'] = $isCompliance;
                $grades[$item->label] = $entry;
                if ($isCompliance) {
                    continue;
                }
                $gwaWeights[$item->label] = (float) $item->weight;
                $gwaGrades[$item->label] = $entry['grade'];
                if ($item->in_smct) {
                    $smctWeights[$item->label] = (float) $item->weight;
                    $smctGrades[$item->label] = $entry['grade'];
                }
            }
            $gwa = $this->compute->weightedAverage($gwaGrades, $gwaWeights);
            $smct = $smctWeights === [] ? null : $this->compute->weightedAverage($smctGrades, $smctWeights);

            $lowDetails = [];
            foreach ($grades as $label => $entry) {
                if (! $entry['compliance'] && $entry['class_record_id'] && $this->compute->isLowGrade($entry['grade'], $rules)) {
                    $lowDetails[$label] = $this->grades->lowGradeDetails($entry['class_record_id'], $sid, $packet->quarter);
                }
            }

            $allMonths = $attendanceMap[$sid] ?? [];
            $months_ = array_intersect_key($allMonths, $quarterKeys);
            $ytdPoints = array_map(fn ($m) => $m['points'], $allMonths);
            $totals = AttendanceDocuments::totals(['months' => $months_]);
            $points = round(array_sum($ytdPoints), 2);
            $mi = mb_substr(trim((string) $st->middlename), 0, 1);
            $last = mb_strtoupper(trim((string) $st->lastname));
            $first = trim((string) $st->firstname);

            $students[] = [
                'id' => $sid,
                'name' => trim("{$last}, {$first}".($mi !== '' ? " {$mi}." : '')),
                'last' => $last, 'first' => $first, 'mi' => $mi,
                'sex' => strtoupper(substr((string) $st->sex, 0, 1)) === 'M' ? 'M' : 'F',
                'scholar' => $scholar,
                'dormer' => self::isDormer($st->dormer, $st->dormer1 ?? null),
                'grades' => $grades,
                'smct' => $smct, 'gwa' => $gwa,
                'gwa_display' => $gwa === null ? null : $this->compute->trunc($gwa, 2),
                'months' => $months_,
                'ytd_months' => $ytdPoints,
                'unexcused_points' => $points,
                'perfect' => ($totals['ET'] + $totals['UT'] + $totals['ECC'] + $totals['UCC'] + $totals['EA'] + $totals['UA']) === 0,
                'standing' => $this->compute->standing($points, $rules),
                'cases' => $caseMap[$sid] ?? [],
                'context' => $contextMap[$sid] ?? ['discipline' => 0, 'clinic' => 0],
                'guidance' => $guidanceMap[$sid] ?? [],
                'low_details' => $lowDetails,
            ];
        }

        // The roster service ranks sex with a strict 'M' test; normalise here so boys always come first.
        usort($students, fn ($a, $b) => [$a['sex'] === 'M' ? 0 : 1, $a['last'], $a['first']] <=> [$b['sex'] === 'M' ? 0 : 1, $b['last'], $b['first']]);

        [$reasons, $reasonAdjustments] = $this->overrides->applyReasons(
            $this->attendance->reasonsForSection($section->id, $start, $end), $section->id, $schoolYear->id, $packet->quarter,
        );

        $nameById = array_column($students, 'name', 'id');
        $named = fn (array $a) => $a + ['name' => $nameById[$a['student_id']] ?? ''];
        $characterOverrides = $this->overrides->characterOverrides($schoolYear->id, $packet->quarter, array_column($students, 'id'));
        $adjustments = [
            'attendance' => array_map($named, $attendanceAdjustments),
            'cases' => array_map($named, $caseAdjustments),
            'profile' => array_map($named, $profileAdjustments),
            'reasons' => $reasonAdjustments,
            'character' => array_values(array_map(fn ($sid, $o) => $named($o + ['student_id' => $sid]), array_keys($characterOverrides), $characterOverrides)),
        ];

        return [
            'meta' => [
                'section_id' => $section->id, 'section' => (string) $section->sectionname, 'level' => (int) $section->levelid,
                'school_year' => $schoolYear->name, 'quarter' => $packet->quarter,
                'quarter_label' => self::QUARTER_LABELS[$packet->quarter] ?? "Quarter {$packet->quarter}",
                'quarter_start' => $start, 'quarter_end' => $end, 'months' => $months, 'ytd_months' => $ytdMonths,
                'adviser' => $this->adviserName($section, $schoolYear),
            ],
            'rules' => $rules->all(),
            'subjects' => $items->map(fn ($i) => [
                'label' => $i->label, 'weight' => (float) $i->weight, 'in_smct' => (bool) $i->in_smct,
                'compliance' => isset($complianceLabels[$i->label]),
            ])->values()->all(),
            'students' => $students,
            'reasons' => $reasons,
            'adjustments' => $adjustments,
            'character_overrides' => $characterOverrides,
            'character_trait_overrides' => $this->overrides->characterTraitOverrides($schoolYear->id, $packet->quarter, array_column($students, 'id')),
        ];
    }

    /** @return list<array{key:string,label:string}> every calendar month from $from's month through $to */
    private function monthList(Carbon $from, Carbon $to): array
    {
        $out = [];
        foreach (CarbonPeriod::create($from->copy()->startOfMonth(), '1 month', $to) as $m) {
            $out[] = ['key' => $m->format('Y-m'), 'label' => strtoupper($m->format('F'))];
        }

        return $out;
    }

    /**
     * The people whose grades fill the Summary of Grading Sheet: one entry per teacher (all the columns they teach), plus
     * one with no user for any column whose class record has no teacher. Frozen on the packet at Submit.
     *
     * @return list<array{user_id:?int,subjects:list<string>}>
     */
    public function gradeTeachers(ScmPacket $packet): array
    {
        $section = Section::findOrFail($packet->section_id);
        $items = $this->resolveGroup($section, $packet->school_year_id)->items;
        $ids = $this->roster->studentsForSection($section->id, $packet->school_year_id)->pluck('id')->map(fn ($i) => (int) $i)->all();

        $gradeMap = $this->grades->forSection($section->id, $packet->school_year_id, $packet->quarter, $items, $ids);

        // forSection() returns every student of each record it read, and reads a record when ANY of our students has a
        // row in it (even an inactive one). Only this section's own students say who teaches its columns — otherwise a
        // stray enrollment drags another section's teacher onto the roster (ERR-2026-0215).
        return $this->grades->teachersFor(array_intersect_key($gradeMap, array_flip($ids)), $items);
    }

    private function resolveGroup(Section $section, int $schoolYearId): ScmSubjectGroup
    {
        $group = ScmSubjectGroup::with('items')
            ->where('school_year_id', $schoolYearId)->where('level_id', $section->levelid)
            ->where(fn ($q) => $q->where('strand', $section->strand)->orWhereNull('strand'))
            ->orderByRaw('strand IS NULL')      // an exact strand match beats the strand-less default
            ->first();

        if (! $group || $group->items->isEmpty()) {
            throw new DomainException("No SCM subject group is configured for Grade {$section->levelid} in this school year. Add one in SCM Settings.");
        }

        return $group;
    }

    /** `students.dormer` is free text from the intake form ("Intern"/"Extern"); `dormer1` is the normalised "Dormer"/"Non-dormer". */
    public static function isDormer(?string $dormer, ?string $dormer1): bool
    {
        return str_contains(mb_strtolower((string) $dormer), 'intern') || mb_strtolower((string) $dormer1) === 'dormer';
    }

    private function scholar(?string $code): ?string
    {
        return ScmOverrideService::scholarLabel($code);
    }

    /** Every adviser of the section (a section may have two), formal names joined — the one who submits signs under them. */
    private function adviserName(Section $section, SchoolYear $schoolYear): ?string
    {
        $term = $this->roster->currentAcademicTerm($schoolYear);
        $ids = \App\Models\FacultyLoading\LoadAssignment::where('academic_term_id', $term->id)
            ->whereNotNull('designation_id')->whereNotNull('user_id')
            ->whereHas('designation', fn ($q) => $q->where('is_active', true)->where('section_id', $section->id)
                ->whereHas('category', fn ($c) => $c->whereIn('code', ['HR_ADV', 'HR_ACAD'])))
            ->orderBy('id')->pluck('user_id')->unique()->values();
        $users = User::whereIn('id', $ids)->get()->keyBy('id');
        $names = $ids->map(fn ($id) => $users->get($id))->filter()->map(fn ($u) => $this->names->formal($u))->values();

        return $names->isEmpty() ? null : $names->implode(' / ');
    }
}
