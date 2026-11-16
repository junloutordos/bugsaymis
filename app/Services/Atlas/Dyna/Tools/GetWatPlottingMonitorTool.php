<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use App\Services\ClassRecord\WatPlottingAccess;
use App\Services\ClassRecord\WatPlottingMonitorService;
use Illuminate\Validation\ValidationException;

/**
 * Plotting Monitoring: when each teacher plotted their weekly assessments against the Wednesday 12 NN deadline, using the page's
 * own service and rules. Class-records administrators and the Assistant CID Chief see every section, a Homeroom Coordinator their
 * own; Dyna also gives the Administrator and OCD every section and a Division Chief or CID Chief their division's teachers.
 */
class GetWatPlottingMonitorTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;
    private const HABIT = ['consistently_early' => 'Consistently early', 'usually_late' => 'Usually late', 'no_plots' => 'No plots', 'not_enough_data' => 'Not enough data'];

    public function __construct(private readonly WatPlottingMonitorService $monitor, private readonly WatPlottingAccess $access) {}

    public function name(): string { return 'get_wat_plotting_monitor'; }

    public function description(): string
    {
        return 'Weekly Assessment Tracker plotting monitoring: for each teacher, how many assessments were plotted in advance, on time or late '
             . 'against the weekly deadline (Wednesday noon), the percentages, a habit label (consistently early, usually late) and whether every '
             . 'section was plotted. Same rules as the Plotting Monitoring page. Defaults to the current week; type can be week, month, '
             . 'semester, year or range. Narrow by section, grade or one teacher. Administrator, OCD, the Assistant CID Chief for Academic '
             . 'Affairs and class-records administrators see every section; Division Chiefs and the CID Chief their division\'s teachers; '
             . 'Homeroom Coordinators their sections.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'type' => ['type' => 'string', 'enum' => ['week', 'month', 'semester', 'year', 'range']],
            'week' => ['type' => 'string', 'description' => 'Any date in the week, YYYY-MM-DD.'],
            'month' => ['type' => 'string', 'description' => 'YYYY-MM.'],
            'semester' => ['type' => 'integer', 'description' => '1 or 2.'],
            'from' => ['type' => 'string'], 'to' => ['type' => 'string'],
            'section' => ['type' => 'string', 'description' => 'Part of a section name, for example Ruby.'],
            'grade' => ['type' => 'integer'],
            'teacher' => ['type' => 'string', 'description' => 'One teacher, name in any order.'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $sy = $this->access->currentSchoolYear();
        if (! $sy) {
            return ['note' => 'No current school year is set.'];
        }

        $scopes = app(DynaScope::class);
        $level = $scopes->level($user);
        $teacherIds = null;
        $showingFor = 'all sections';

        if ($level === DynaScope::ALL) {
            $scope = $this->access->everySection($sy);
        } elseif ($page = $this->access->forUser($user, $sy)) {
            $scope = $page;
            $showingFor = $page['all'] ? 'all sections' : 'your sections';
        } elseif ($level === DynaScope::DIVISION) {
            $scope = $this->access->everySection($sy);
            $teacherIds = User::whereIn('division_id', $scopes->divisionIds($user) ?: [0])->pluck('id')->all();
            $showingFor = $scopes->label($user);
        } else {
            return ['error' => 'Plotting Monitoring is for Homeroom Coordinators, the Assistant CID Chief for Academic Affairs and administrators.'];
        }

        try {
            $period = $this->monitor->resolvePeriod($sy, array_intersect_key($input, array_flip(['type', 'week', 'month', 'semester', 'from', 'to'])));
        } catch (ValidationException $e) {
            return ['error' => collect($e->errors())->flatten()->first()];
        } catch (\Throwable) {
            return ['error' => 'I could not read that period. Use a type of week, month, semester, year or range, with dates as YYYY-MM-DD.'];
        }

        $filters = [];
        if (! empty($input['section'])) {
            $match = collect($scope['sections'])->first(fn ($s) => stripos($s['label'], (string) $input['section']) !== false);
            if (! $match) {
                return ['note' => "No section matching \"{$input['section']}\" in your scope."];
            }
            $filters['section_id'] = $match['id'];
        }
        if (! empty($input['grade'])) {
            $filters['grade'] = (int) $input['grade'];
        }
        if (! empty($input['teacher'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['teacher'], 'class-records.admin');
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one teacher matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No teacher found matching \"{$input['teacher']}\" in your scope."];
            }
            $filters['teacher_id'] = $found['user']->id;
        }

        $report = $this->monitor->report($sy, $period, $scope['section_ids'], $filters);
        $teachers = collect($report['teachers']);
        $kpis = $report['kpis'];

        if ($teacherIds !== null) {
            $teachers = $teachers->whereIn('teacher_id', $teacherIds)->values();
            $countable = $teachers->sum(fn ($t) => $t['advance'] + $t['on_time'] + $t['late']);
            $kpis = [
                'plots' => (int) $teachers->sum('total'), 'countable' => (int) $countable, 'teachers' => $teachers->count(),
                'advance_pct' => $countable ? round($teachers->sum('advance') / $countable * 100, 1) : 0.0,
                'on_time_pct' => $countable ? round($teachers->sum('on_time') / $countable * 100, 1) : 0.0,
                'late_pct' => $countable ? round($teachers->sum('late') / $countable * 100, 1) : 0.0,
                'usually_late' => $teachers->where('habit', 'usually_late')->count(), 'consistently_early' => $teachers->where('habit', 'consistently_early')->count(),
            ];
        }

        $rows = $teachers->take(self::LIMIT)->map(fn ($t) => [
            'teacher' => $t['name'], 'plots' => $t['total'], 'advance_pct' => $t['advance_pct'], 'on_time_pct' => $t['on_time_pct'], 'late_pct' => $t['late_pct'],
            'habit' => self::HABIT[$t['habit']] ?? ucfirst(str_replace('_', ' ', (string) $t['habit'])),
            'sections' => ($t['coverage']['sections_total'] ?? 0) > 0 ? (($t['coverage']['complete'] ?? false) ? 'All plotted' : 'Some missing') : '—',
        ])->all();

        return [
            'period' => $period['label'], 'showing_for' => $showingFor, 'kpis' => $kpis, 'teachers' => $teachers->count(), 'showing' => count($rows),
            'ui' => [$this->tableCard('Plotting monitoring: '.$period['label'].' ('.$showingFor.')', [
                ['key' => 'teacher', 'label' => 'Teacher'], ['key' => 'plots', 'label' => 'Plots', 'align' => 'right'], ['key' => 'advance_pct', 'label' => 'Advance %', 'align' => 'right'],
                ['key' => 'on_time_pct', 'label' => 'On time %', 'align' => 'right'], ['key' => 'late_pct', 'label' => 'Late %', 'align' => 'right'],
                ['key' => 'habit', 'label' => 'Habit'], ['key' => 'sections', 'label' => 'Sections'],
            ], $rows, null, $teachers->count() > self::LIMIT ? 'First '.self::LIMIT.' of '.$teachers->count().' by lateness. Name a teacher or section to narrow it.' : 'Latest plots are judged against the Wednesday 12 NN deadline', 'wat-plotting')],
        ];
    }
}
