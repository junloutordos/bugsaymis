<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaStudentScope;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Students' attendance from class records, within the asker's scope. Counts are safe to say aloud; student names appear only
 * in a private column on the screen card (see DynaPrivacy).
 */
class GetStudentAttendanceTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_student_attendance'; }

    public function description(): string
    {
        return 'Student attendance recorded in class records over recent days: totals by status (present, absent, late, excused...) and, '
             . 'on screen, a per-student table. Limited to the classes the user may see: all for the Administrator and OCD, the division\'s '
             . 'teachers for a Division Chief or CID Chief, otherwise the user\'s own classes. Narrow by section, subject, one student '
             . '(name in any order) or number of days (default 7). Student names are private: never say them aloud.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'days' => ['type' => 'integer', 'description' => 'How many days back, 1 to 90. Default 7.'],
            'section' => ['type' => 'string', 'description' => 'Part of the year level and section, for example G7-A.'],
            'subject' => ['type' => 'string'],
            'student' => ['type' => 'string', 'description' => 'One student, name in any order.'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $scope = app(DynaStudentScope::class);
        $days = max(1, min(90, (int) ($input['days'] ?? 7)));
        $from = now()->subDays($days - 1)->toDateString();

        $base = DB::table('class_record_attendance_records as r')
            ->join('class_record_attendance_dates as d', 'd.id', '=', 'r.class_record_attendance_date_id')
            ->join('class_record_students as s', 's.id', '=', 'r.class_record_student_id')
            ->join('class_record_quarters as q', 'q.id', '=', 's.class_record_quarter_id')
            ->join('class_records as c', 'c.id', '=', 'q.class_record_id')
            ->whereIn('c.id', $scope->classRecordIds($user))
            ->whereBetween('d.date', [$from, now()->toDateString()])
            ->when(! empty($input['section']), fn ($q) => $q->where('c.year_level_section', 'like', '%'.addcslashes(trim((string) $input['section']), '%_\\').'%'))
            ->when(! empty($input['subject']), fn ($q) => $q->where('c.subject_name', 'like', '%'.addcslashes(trim((string) $input['subject']), '%_\\').'%'));

        if (! empty($input['student'])) {
            foreach (preg_split('/[\s,]+/', Str::ascii((string) $input['student']), -1, PREG_SPLIT_NO_EMPTY) as $token) {
                if (mb_strlen($token) >= 2) {
                    $like = '%'.addcslashes($token, '%_\\').'%';
                    $base->where(fn ($w) => $w->where('s.family_name', 'like', $like)->orWhere('s.given_name', 'like', $like));
                }
            }
        }

        $summary = (clone $base)->selectRaw('r.status, count(*) c')->groupBy('r.status')->pluck('c', 'r.status')->map(fn ($c) => (int) $c)->all();
        if (array_sum($summary) === 0) {
            return ['match' => 'none', 'days' => $days, 'showing_for' => $scope->label($user), 'note' => 'No attendance records found for that in '.$scope->label($user).'.'];
        }

        $perStudent = (clone $base)->selectRaw('s.student_id, max(s.family_name) family, max(s.given_name) given, max(c.year_level_section) section,
            sum(r.status in ("absent","unexcused_absence","excused_absence","cut_class")) absent, sum(r.status in ("late","tardy","excused_tardy","unexcused_tardy")) late,
            sum(r.status = "excused") excused, sum(r.status = "present") present')
            ->groupBy('s.student_id')->orderByDesc('absent')->orderByDesc('late')->limit(self::LIMIT)->get();

        $rows = $perStudent->map(fn ($p) => [
            'student' => trim($p->given.' '.$p->family), 'section' => $p->section, 'absent' => (int) $p->absent, 'late' => (int) $p->late,
            'excused' => (int) $p->excused, 'present' => (int) $p->present,
        ])->all();

        return [
            'days' => $days, 'from' => $from, 'showing_for' => $scope->label($user), 'summary' => $summary,
            'students_with_records' => (clone $base)->distinct()->count('s.student_id'),
            'ui' => [
                $this->metricsCard(collect($summary)->map(fn ($n, $k) => ['label' => ucfirst(str_replace('_', ' ', $k)), 'value' => (string) $n])->values()->all()),
                $this->tableCard('Student attendance, last '.$days.' days ('.$scope->label($user).')', [
                    ['key' => 'student', 'label' => 'Student', 'private' => true], ['key' => 'section', 'label' => 'Section'],
                    ['key' => 'absent', 'label' => 'Absent', 'align' => 'right'], ['key' => 'late', 'label' => 'Late', 'align' => 'right'],
                    ['key' => 'excused', 'label' => 'Excused', 'align' => 'right'], ['key' => 'present', 'label' => 'Present', 'align' => 'right'],
                ], $rows, null, 'Shown on screen only. Most absences first.', 'student-attendance'),
            ],
        ];
    }
}
