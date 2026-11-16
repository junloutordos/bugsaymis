<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;

/** Faculty load assignments: units by type, total and load status per teacher, within the asker's scope. */
class GetFacultyLoadsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_faculty_loads'; }

    public function description(): string
    {
        return 'Faculty load assignments for the current school year: teaching, research, administrative, co-curricular and committee units, '
             . 'total units and load status (underload, full load, overload). The whole campus for the Administrator and OCD, a division '
             . 'for a Division Chief or CID Chief, otherwise the user\'s own load. Narrow by teacher (name in any order) or load status.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'employee' => ['type' => 'string'],
            'load_status' => ['type' => 'string', 'enum' => ['underload', 'full_load', 'overload']],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $scope = app(DynaScope::class);
        $year = SchoolYear::where('is_current', true)->first();
        if (! $year) {
            return ['note' => 'No current school year is set.'];
        }

        $people = $scope->applyToUsers(User::query(), $user, 'faculty_loading.view');
        $query = FacultyLoad::query()->where('school_year_id', $year->id)->whereIn('user_id', $people->select('id'));

        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee'], 'faculty_loading.view');
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }
            $query->where('user_id', $found['user']->id);
        }

        $counts = (clone $query)->selectRaw('load_status, count(*) c')->groupBy('load_status')->pluck('c', 'load_status')->map(fn ($c) => (int) $c)->all();
        if (! empty($input['load_status'])) {
            $query->where('load_status', $input['load_status']);
        }

        $total = (clone $query)->count();
        $page = (clone $query)->orderByDesc('total_units')->limit(self::LIMIT)->get();
        $names = User::whereIn('id', $page->pluck('user_id'))->pluck('name', 'id');
        $rows = $page->map(fn (FacultyLoad $l) => [
            'teacher' => $names[$l->user_id] ?? '—', 'teaching' => (float) $l->teaching_units, 'research' => (float) $l->research_units, 'admin' => (float) $l->admin_units,
            'cocurricular' => (float) $l->cocurricular_units, 'committee' => (float) $l->committee_units, 'total' => (float) $l->total_units,
            'status' => str_replace('_', ' ', (string) $l->load_status), 'locked' => $l->is_locked ? 'Yes' : 'No',
        ])->all();
        $showingFor = $scope->label($user, 'faculty_loading.view');

        return [
            'school_year' => $year->name, 'showing_for' => $showingFor, 'teachers' => $total, 'count_by_status' => $counts, 'showing' => count($rows),
            'ui' => [$this->tableCard('Faculty loads, '.$year->name.' ('.$showingFor.')', [
                ['key' => 'teacher', 'label' => 'Teacher'], ['key' => 'teaching', 'label' => 'Teaching', 'align' => 'right'], ['key' => 'research', 'label' => 'Research', 'align' => 'right'],
                ['key' => 'admin', 'label' => 'Admin', 'align' => 'right'], ['key' => 'cocurricular', 'label' => 'Co-curr.', 'align' => 'right'], ['key' => 'committee', 'label' => 'Committee', 'align' => 'right'],
                ['key' => 'total', 'label' => 'Total', 'align' => 'right'], ['key' => 'status', 'label' => 'Status'], ['key' => 'locked', 'label' => 'Locked'],
            ], $rows, null, $total > self::LIMIT ? 'Top '.self::LIMIT.' of '.$total.' by total units.' : 'Highest total units first', 'faculty-loads')],
        ];
    }
}
