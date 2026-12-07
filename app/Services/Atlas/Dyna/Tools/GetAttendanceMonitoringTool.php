<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\Division;
use App\Models\User;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use App\Services\HR\AttendanceMonitoringService;
use Carbon\Carbon;

/** The Attendance Monitoring page: who is present, late, absent, on leave or working from home on a day, within the asker's lens. */
class GetAttendanceMonitoringTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function __construct(private readonly AttendanceMonitoringService $monitoring) {}

    public function name(): string { return 'get_attendance_monitoring'; }

    public function description(): string
    {
        return 'Employee attendance on a day, the same roster as the Attendance Monitoring page: counts of present, half day, absent, '
             . 'on leave, holiday, WFH, official business and not yet recorded, and each person\'s status, time in and out, hours and '
             . 'minutes late. Defaults to today. The whole campus for the Administrator, OCD and HR; a Division Chief sees their own '
             . 'division. Optionally narrow by division name, by one employee (any form of their name), or by status. Requires the '
             . 'attendance monitoring permission.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Default today (Philippine time).'],
                'division' => ['type' => 'string', 'description' => 'A division name, for campus-wide viewers.'],
                'employee' => ['type' => 'string', 'description' => 'One employee: name in any order, nickname, email or number.'],
                'status' => ['type' => 'string', 'enum' => ['present', 'half_day', 'absent', 'on_leave', 'holiday', 'wfh', 'on_official_business', 'on_study_leave', 'not_yet_recorded']],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        try {
            $date = isset($input['date']) && $input['date'] !== '' ? Carbon::createFromFormat('Y-m-d', (string) $input['date'])->toDateString() : now()->toDateString();
        } catch (\Throwable) {
            return ['error' => 'I could not read that date. Use the form YYYY-MM-DD.'];
        }

        $requested = null;
        if (! empty($input['division'])) {
            $requested = Division::where('status', 'active')->where('division_name', 'like', '%'.addcslashes(trim((string) $input['division']), '%_\\').'%')->value('id');
        }
        [$divisionId, $campus] = $this->monitoring->lens($user, $requested);

        $data = $this->monitoring->buildRoster($divisionId, $date);
        $roster = collect($data['roster']);

        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee']);
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }
            $roster = $roster->where('user_id', $found['user']->id)->values();
        }
        if (! empty($input['status'])) {
            $roster = $roster->where('status', $input['status'])->values();
        }

        $showingFor = $divisionId ? (Division::whereKey($divisionId)->value('division_name') ?? 'your division') : 'the whole campus';
        $summary = collect($data['summary'])->filter(fn ($n) => $n > 0)->all();
        $rows = $roster->take(self::LIMIT)->map(fn ($r) => [
            'name' => $r['name'],
            'status' => $r['status_label'],
            'in' => $r['time_in_am'] ?: '—',
            'out' => $r['time_out_pm'] ?: ($r['time_out_am'] ?: '—'),
            'hours' => $r['hours_worked'] !== null ? (float) $r['hours_worked'] : null,
            'late_min' => (int) ($r['late_minutes'] ?? 0),
        ])->all();

        return [
            'date' => $date,
            'showing_for' => $showingFor,
            'summary' => $data['summary'],
            'people' => $roster->count(),
            'showing' => count($rows),
            'ui' => [
                $this->metricsCard(collect($summary)->map(fn ($n, $k) => ['label' => ucfirst(str_replace('_', ' ', $k)), 'value' => (string) $n])->values()->all()),
                $this->tableCard('Attendance on '.Carbon::parse($date)->format('F j, Y').' ('.$showingFor.')', [
                    ['key' => 'name', 'label' => 'Employee'], ['key' => 'status', 'label' => 'Status'], ['key' => 'in', 'label' => 'In'],
                    ['key' => 'out', 'label' => 'Out'], ['key' => 'hours', 'label' => 'Hours', 'align' => 'right'], ['key' => 'late_min', 'label' => 'Late (min)', 'align' => 'right'],
                ], $rows, null, $roster->count() > self::LIMIT ? 'First '.self::LIMIT.' of '.$roster->count().'. Narrow it by division, person or status.' : null, 'attendance-'.$date),
            ],
        ];
    }
}
