<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\HomeroomAttendance\AttendanceSetting;
use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmStudentOverride;
use App\Services\AuditLogger;
use App\Services\HomeroomAttendance\RosterService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual corrections layered over the system SCM data. Overrides REPLACE a monthly attendance count (0 is a
 * value); manual cases are ADDED to the Discipline module's cases. Both are applied by ScmDataCollector before
 * points/standing are computed, so every document uses the corrected numbers.
 */
class ScmOverrideService
{
    public const CATEGORIES = ['ET', 'UT', 'ECC', 'UCC', 'EA', 'UA'];

    public const CATEGORY_LABELS = [
        'ET' => 'Excused tardy', 'UT' => 'Unexcused tardy', 'ECC' => 'Excused cutting',
        'UCC' => 'Unexcused cutting', 'EA' => 'Excused absence', 'UA' => 'Unexcused absence',
    ];

    public const SCHOLAR_VALUES = ['City', 'Regional', 'None'];

    public function __construct(
        private RosterService $roster,
        private ScmAttendanceSource $attendance,
    ) {
    }

    public static function monthLabel(string $ym): string
    {
        return Carbon::parse($ym.'-01')->format('F Y');
    }

    /**
     * @param  array<int,array<string,array>>  $map  student => month => counts (ScmAttendanceSource shape)
     * @param  list<int>  $studentIds
     * @param  list<string>  $monthKeys  months in scope (YYYY-MM)
     * @return array{0:array,1:list<array>} [adjusted map, adjustments]
     */
    public function applyAttendance(array $map, int $sectionId, int $schoolYearId, array $studentIds, array $monthKeys): array
    {
        if ($studentIds === [] || $monthKeys === []) {
            return [$map, []];
        }

        $weights = AttendanceSetting::deductionPoints();
        $adjustments = [];
        $touched = [];

        $overrides = ScmAttendanceOverride::where('section_id', $sectionId)->where('school_year_id', $schoolYearId)
            ->whereIn('student_id', $studentIds)->whereIn('month', $monthKeys)
            ->orderBy('month')->orderBy('student_id')->orderBy('category')->get();

        foreach ($overrides as $o) {
            $sid = (int) $o->student_id;
            $month = $map[$sid][$o->month] ?? ['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0, 'points' => 0.0];
            $adjustments[] = [
                'student_id' => $sid, 'month' => $o->month, 'category' => $o->category,
                'system' => (int) $month[$o->category], 'value' => (int) $o->value,
                'reason' => $o->reason, 'updated_by' => $o->updated_by,
            ];
            $month[$o->category] = (int) $o->value;
            $map[$sid][$o->month] = $month;
            $touched["{$sid}|{$o->month}"] = [$sid, $o->month];
        }

        foreach ($touched as [$sid, $m]) {
            $c = $map[$sid][$m];
            $map[$sid][$m]['points'] = round($c['UT'] * $weights['tardy'] + $c['UCC'] * $weights['cutting'] + $c['UA'] * $weights['absence'], 2);
        }

        return [$map, $adjustments];
    }

    /**
     * @param  array<int,list<array>>  $caseMap
     * @param  array<int,array{discipline:int,clinic:int}>  $contextMap
     * @param  list<int>  $studentIds
     * @return array{0:array,1:array,2:list<array>} [caseMap, contextMap, adjustments]
     */
    public function mergeCases(array $caseMap, array $contextMap, int $sectionId, int $schoolYearId, array $studentIds, string $start, string $end): array
    {
        if ($studentIds === []) {
            return [$caseMap, $contextMap, []];
        }

        $adjustments = [];
        $manual = ScmManualCase::where('section_id', $sectionId)->where('school_year_id', $schoolYearId)
            ->whereIn('student_id', $studentIds)->whereBetween('incident_date', [$start, $end])
            ->orderBy('incident_date')->orderBy('id')->get();

        foreach ($manual as $c) {
            $sid = (int) $c->student_id;
            $row = [
                'case_no' => 'MANUAL-'.$c->id, 'offense' => $c->offense, 'date' => $c->incident_date->toDateString(),
                'status' => $c->status, 'sanction' => $c->action_taken, 'resolution' => null, 'interventions' => null, 'manual' => true,
            ];
            $caseMap[$sid][] = $row;
            $contextMap[$sid]['discipline'] = ($contextMap[$sid]['discipline'] ?? 0) + 1;
            $adjustments[] = $row + ['student_id' => $sid, 'id' => $c->id, 'reason' => $c->reason];
        }

        foreach ($caseMap as &$list) {
            usort($list, fn ($a, $b) => strcmp($a['date'], $b['date']));
        }

        return [$caseMap, $contextMap, $adjustments];
    }

    /** `students.schocat` is free text; the documents only know Regional / City / none. */
    public static function scholarLabel(?string $code): ?string
    {
        $c = mb_strtolower((string) $code);

        return str_contains($c, 'region') ? 'Regional' : (str_contains($c, 'city') ? 'City' : null);
    }

    /** @param list<int> $studentIds @return array<int,array{value:?string,reason:string,updated_by:?int}> */
    public function scholarOverrides(int $schoolYearId, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $out = [];
        foreach (ScmStudentOverride::where('school_year_id', $schoolYearId)->where('field', 'scholar')
            ->whereIn('student_id', $studentIds)->get() as $o) {
            $out[(int) $o->student_id] = ['value' => $o->value === 'None' ? null : $o->value, 'reason' => $o->reason, 'updated_by' => $o->updated_by];
        }

        return $out;
    }

    /** @param list<array{student_id:int,value:?string}> $changes null value resets to the system category */
    public function saveScholar(ScmPacket $p, array $changes, ?string $reason, int $userId): void
    {
        $reason = trim((string) $reason);
        $roster = $this->rosterIds($p);

        foreach ($changes as $c) {
            if (! in_array((int) $c['student_id'], $roster, true)) {
                throw ValidationException::withMessages(['changes' => 'A student in the changes is not on this section\'s roster.']);
            }
            if ($c['value'] !== null && ! in_array($c['value'], self::SCHOLAR_VALUES, true)) {
                throw ValidationException::withMessages(['changes' => 'Scholar category must be City, Regional or None.']);
            }
        }
        if ($reason === '' && collect($changes)->contains(fn ($c) => $c['value'] !== null)) {
            throw ValidationException::withMessages(['reason' => 'A reason is required when changing a value.']);
        }

        DB::transaction(function () use ($p, $changes, $reason, $userId) {
            foreach ($changes as $c) {
                $key = ['school_year_id' => $p->school_year_id, 'student_id' => (int) $c['student_id'], 'field' => 'scholar'];
                if ($c['value'] === null) {
                    ScmStudentOverride::where($key)->delete();

                    continue;
                }
                ScmStudentOverride::updateOrCreate($key, ['value' => $c['value'], 'reason' => $reason, 'updated_by' => $userId]);
            }
            AuditLogger::log([
                'user_id' => $userId, 'action' => 'scm.adjustments.scholar',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['reason' => $reason, 'changes' => $changes],
            ]);
        });
    }

    /** @return list<string> YYYY-MM from the school year's first quarter start through the packet quarter's end */
    public function allowedMonths(ScmPacket $p): array
    {
        $start = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->whereNotNull('start_date')->min('start_date');
        $end = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->where('quarter', $p->quarter)->value('end_date');
        if (! $start || ! $end) {
            return [];
        }

        $out = [];
        foreach (CarbonPeriod::create(Carbon::parse($start)->startOfMonth(), '1 month', Carbon::parse($end)) as $m) {
            $out[] = $m->format('Y-m');
        }

        return $out;
    }

    /** @param list<array{student_id:int,month:string,category:string,value:?int}> $changes */
    public function saveAttendance(ScmPacket $p, array $changes, ?string $reason, int $userId): void
    {
        $reason = trim((string) $reason);
        $allowed = $this->allowedMonths($p);
        $roster = $this->rosterIds($p);

        foreach ($changes as $c) {
            if (! in_array((int) $c['student_id'], $roster, true)) {
                throw ValidationException::withMessages(['changes' => 'A student in the changes is not on this section\'s roster.']);
            }
            if (! in_array($c['month'], $allowed, true)) {
                throw ValidationException::withMessages(['changes' => "{$c['month']} is outside this packet's school-year range."]);
            }
            if (! in_array($c['category'], self::CATEGORIES, true)) {
                throw ValidationException::withMessages(['changes' => "Unknown category {$c['category']}."]);
            }
            if ($c['value'] !== null && ($c['value'] < 0 || $c['value'] > 31)) {
                throw ValidationException::withMessages(['changes' => 'Counts must be between 0 and 31.']);
            }
        }
        if ($reason === '' && collect($changes)->contains(fn ($c) => $c['value'] !== null)) {
            throw ValidationException::withMessages(['reason' => 'A reason is required when changing a value.']);
        }

        DB::transaction(function () use ($p, $changes, $reason, $userId) {
            foreach ($changes as $c) {
                $key = ['section_id' => $p->section_id, 'school_year_id' => $p->school_year_id,
                    'student_id' => (int) $c['student_id'], 'month' => $c['month'], 'category' => $c['category']];
                if ($c['value'] === null) {
                    ScmAttendanceOverride::where($key)->delete();

                    continue;
                }
                ScmAttendanceOverride::updateOrCreate($key, ['value' => (int) $c['value'], 'reason' => $reason, 'updated_by' => $userId]);
            }
            AuditLogger::log([
                'user_id' => $userId, 'action' => 'scm.adjustments.attendance',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['reason' => $reason, 'changes' => $changes],
            ]);
        });
    }

    public function saveCase(ScmPacket $p, array $data, int $userId, ?ScmManualCase $case = null): ScmManualCase
    {
        $case && $this->assertOwns($p, $case);

        if (! in_array((int) $data['student_id'], $this->rosterIds($p), true)) {
            throw ValidationException::withMessages(['student_id' => 'That student is not on this section\'s roster.']);
        }
        $window = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->where('quarter', $p->quarter)->first();
        $date = Carbon::parse($data['incident_date'])->toDateString();
        if (! $window || $date < $window->start_date->toDateString() || $date > $window->end_date->toDateString()) {
            throw ValidationException::withMessages(['incident_date' => 'The incident date must fall inside this packet\'s quarter.']);
        }

        $fields = [
            'student_id' => (int) $data['student_id'], 'incident_date' => $date, 'offense' => $data['offense'],
            'status' => $data['status'], 'action_taken' => $data['action_taken'] ?? null, 'reason' => $data['reason'], 'updated_by' => $userId,
        ];

        $saved = DB::transaction(function () use ($p, $case, $fields, $userId) {
            $saved = $case
                ? tap($case)->update($fields)
                : ScmManualCase::create($fields + ['section_id' => $p->section_id, 'school_year_id' => $p->school_year_id, 'created_by' => $userId]);
            AuditLogger::log([
                'user_id' => $userId, 'action' => $case ? 'scm.adjustments.case.update' : 'scm.adjustments.case.create',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['case_id' => $saved->id] + $fields,
            ]);

            return $saved;
        });

        return $saved->fresh();
    }

    public function deleteCase(ScmPacket $p, ScmManualCase $case, int $userId): void
    {
        $this->assertOwns($p, $case);
        DB::transaction(function () use ($p, $case, $userId) {
            AuditLogger::log([
                'user_id' => $userId, 'action' => 'scm.adjustments.case.delete',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['case_id' => $case->id, 'offense' => $case->offense, 'student_id' => $case->student_id],
            ]);
            $case->delete();
        });
    }

    /** Everything the packet page needs to edit adjustments (system values come from the raw sources, not the adjusted map). */
    public function panel(ScmPacket $p): array
    {
        $window = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->where('quarter', $p->quarter)->firstOrFail();
        $start = $window->start_date->toDateString();
        $end = $window->end_date->toDateString();

        $roster = $this->roster->studentsForSection($p->section_id, $p->school_year_id);
        $ids = $roster->pluck('id')->map(fn ($i) => (int) $i)->all();
        $names = [];
        foreach ($roster as $s) {
            $names[(int) $s->id] = mb_strtoupper(trim((string) $s->lastname)).', '.trim((string) $s->firstname);
        }

        $months = [];
        foreach (CarbonPeriod::create($window->start_date->copy()->startOfMonth(), '1 month', $window->end_date) as $m) {
            $months[] = ['key' => $m->format('Y-m'), 'label' => strtoupper($m->format('F'))];
        }
        $keys = array_column($months, 'key');

        $overrides = [];
        foreach (ScmAttendanceOverride::where('section_id', $p->section_id)->where('school_year_id', $p->school_year_id)
            ->whereIn('student_id', $ids)->whereIn('month', $keys)->get() as $o) {
            $overrides["{$o->student_id}|{$o->month}|{$o->category}"] = ['value' => (int) $o->value, 'reason' => $o->reason];
        }

        $cases = ScmManualCase::where('section_id', $p->section_id)->where('school_year_id', $p->school_year_id)
            ->whereIn('student_id', $ids)->whereBetween('incident_date', [$start, $end])
            ->orderBy('incident_date')->orderBy('id')->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'student_id' => (int) $c->student_id, 'name' => $names[(int) $c->student_id] ?? '',
                'incident_date' => $c->incident_date->toDateString(), 'offense' => $c->offense, 'status' => $c->status,
                'action_taken' => $c->action_taken, 'reason' => $c->reason,
            ])->values()->all();

        $scholarOv = $this->scholarOverrides($p->school_year_id, $ids);
        $scholars = [];
        foreach ($roster as $s) {
            $sid = (int) $s->id;
            $scholars[$sid] = [
                'system' => self::scholarLabel($s->schocat) ?? 'None',
                'override' => isset($scholarOv[$sid]) ? ($scholarOv[$sid]['value'] ?? 'None') : null,
                'reason' => $scholarOv[$sid]['reason'] ?? null,
            ];
        }

        return [
            'students' => array_map(fn ($id) => ['id' => $id, 'name' => $names[$id]], $ids),
            'months' => $months,
            'system' => $this->attendance->forSection($p->section_id, $ids, $start, $end),
            'overrides' => $overrides,
            'cases' => $cases,
            'quarter' => ['start' => $start, 'end' => $end],
            'scholars' => $scholars,
        ];
    }

    /** @return list<int> */
    private function rosterIds(ScmPacket $p): array
    {
        return $this->roster->studentsForSection($p->section_id, $p->school_year_id)->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    private function assertOwns(ScmPacket $p, ScmManualCase $case): void
    {
        abort_unless($case->section_id === $p->section_id && $case->school_year_id === $p->school_year_id, 404);
    }
}
