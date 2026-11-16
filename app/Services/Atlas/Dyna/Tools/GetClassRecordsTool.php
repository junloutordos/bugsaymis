<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\ClassRecord\ClassRecord;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaStudentScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Facades\DB;

/** Class records within the asker's scope: subject, section, teacher, submission status and how many students. */
class GetClassRecordsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_class_records'; }

    public function description(): string
    {
        return 'Lists class records (subject, section, teacher, status draft/submitted/checked/archived, number of students). The whole '
             . 'campus for the Administrator and OCD, the division\'s teachers for a Division Chief or CID Chief, otherwise the classes the '
             . 'user teaches. Filter by status or a search word (subject, section or teacher). It does not list student names or grades.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'status' => ['type' => 'string', 'enum' => ['draft', 'submitted', 'checked', 'archived']],
            'search' => ['type' => 'string', 'description' => 'A word in the subject, section or teacher name.'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $scope = app(DynaStudentScope::class);
        $visible = ClassRecord::query()->whereIn('id', $scope->classRecordIds($user));
        $counts = (clone $visible)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all();

        // A teacher's name may be typed in any order ("Juan Dela Cruz" or "Dela Cruz, Juan"), so resolve it with the finder as well as a plain substring.
        $teacherIds = collect();
        if (! empty($input['search'])) {
            $like = '%'.addcslashes(trim((string) $input['search']), '%_\\').'%';
            $teacherIds = User::where('name', 'like', $like)->pluck('id');
            $found = app(EmployeeFinder::class)->find($user, (string) $input['search']);
            if ($found['status'] === 'found') {
                $teacherIds->push($found['user']->id);
            }
        }

        $q = (clone $visible)
            ->when(! empty($input['status']), fn ($q) => $q->where('status', $input['status']))
            ->when(! empty($input['search']), function ($q) use ($input, $teacherIds) {
                $like = '%'.addcslashes(trim((string) $input['search']), '%_\\').'%';
                $q->where(fn ($w) => $w->where('subject_name', 'like', $like)->orWhere('year_level_section', 'like', $like)
                    ->orWhereIn('teacher_id', $teacherIds));
            });

        $total = (clone $q)->count();
        if ($total === 0) {
            return ['total' => 0, 'showing_for' => $scope->label($user), 'note' => 'No class records match in '.$scope->label($user).'.'];
        }

        $page = (clone $q)->orderByDesc('updated_at')->limit(self::LIMIT)->get();
        $teachers = User::whereIn('id', $page->pluck('teacher_id'))->pluck('name', 'id');
        $students = DB::table('class_record_students')->join('class_record_quarters', 'class_record_quarters.id', '=', 'class_record_students.class_record_quarter_id')
            ->whereIn('class_record_quarters.class_record_id', $page->pluck('id'))->where('class_record_students.is_active', 1)
            ->selectRaw('class_record_quarters.class_record_id id, count(distinct class_record_students.student_id) n')->groupBy('class_record_quarters.class_record_id')->pluck('n', 'id');

        $rows = $page->map(fn (ClassRecord $c) => [
            'subject' => $c->subject_name, 'section' => $c->year_level_section, 'teacher' => $teachers[$c->teacher_id] ?? '—',
            'status' => $c->status, 'students' => (int) ($students[$c->id] ?? 0), 'school_year' => $c->school_year,
        ])->all();

        return [
            'showing_for' => $scope->label($user), 'total' => $total, 'count_by_status' => $counts, 'showing' => count($rows),
            'ui' => [$this->tableCard('Class records ('.$scope->label($user).')', [
                ['key' => 'subject', 'label' => 'Subject'], ['key' => 'section', 'label' => 'Section'], ['key' => 'teacher', 'label' => 'Teacher'],
                ['key' => 'status', 'label' => 'Status'], ['key' => 'students', 'label' => 'Students', 'align' => 'right'], ['key' => 'school_year', 'label' => 'School year'],
            ], $rows, null, $total > self::LIMIT ? 'Latest '.self::LIMIT.' of '.$total.'. Narrow it by status or a search word.' : 'Most recently updated first', 'class-records')],
        ];
    }
}
