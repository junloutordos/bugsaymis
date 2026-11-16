<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use App\Services\ClassRecord\WatPlottingAccess;
use App\Services\ClassRecord\WatPlottingMonitorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The teacher's own plotting: what they plotted, how it was judged against the deadline, and what is still not plotted. */
class GetMyWatTool implements DynaTool
{
    use BuildsCards;

    public function __construct(private readonly WatPlottingMonitorService $monitor, private readonly WatPlottingAccess $access) {}

    public function name(): string { return 'get_my_wat'; }

    public function description(): string
    {
        return 'The user\'s OWN Weekly Assessment Tracker plotting: how many assessments they plotted in advance, on time or late, and which '
             . 'dated assessments are not plotted yet. Defaults to the current month; type can be week, month, semester, year or range.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'type' => ['type' => 'string', 'enum' => ['week', 'month', 'semester', 'year', 'range']],
            'week' => ['type' => 'string'], 'month' => ['type' => 'string'], 'semester' => ['type' => 'integer'], 'from' => ['type' => 'string'], 'to' => ['type' => 'string'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $sy = $this->access->currentSchoolYear();
        if (! $sy) {
            return ['note' => 'No current school year is set.'];
        }

        try {
            $period = $this->monitor->resolvePeriod($sy, ['type' => 'month'] + array_intersect_key($input, array_flip(['type', 'week', 'month', 'semester', 'from', 'to'])));
        } catch (ValidationException $e) {
            return ['error' => collect($e->errors())->flatten()->first()];
        } catch (\Throwable) {
            return ['error' => 'I could not read that period. Use a type of week, month, semester, year or range, with dates as YYYY-MM-DD.'];
        }

        $report = $this->monitor->report($sy, $period, null, ['teacher_id' => $user->id]);
        $plots = $report['plots'];

        $unplotted = DB::table('class_record_assessment_dates as d')
            ->join('class_record_assessments as a', 'a.id', '=', 'd.class_record_assessment_id')
            ->join('class_record_quarters as q', 'q.id', '=', 'a.class_record_quarter_id')
            ->join('class_records as r', 'r.id', '=', 'q.class_record_id')
            ->where('r.school_year_id', $sy->id)->where('r.teacher_id', $user->id)->where('r.status', '<>', 'archived')
            ->whereNull('d.plotted_at')->whereBetween('d.activity_date', [$period['from'], $period['to']])
            ->orderBy('d.activity_date')->limit(30)
            ->get(['a.title', 'r.subject_name', 'r.year_level_section', 'd.activity_date']);

        $plottedRows = $plots->sortByDesc('activity_date')->take(30)->map(fn ($p) => [
            'date' => (string) $p['activity_date'], 'subject' => $p['subject'], 'section' => $p['section'], 'assessment' => $p['title'], 'result' => str_replace('_', ' ', (string) $p['status']),
        ])->values()->all();
        $unplottedRows = $unplotted->map(fn ($u) => ['date' => (string) $u->activity_date, 'subject' => $u->subject_name, 'section' => $u->year_level_section, 'assessment' => $u->title])->all();
        $countBy = $plots->countBy('status');

        return [
            'period' => $period['label'], 'plotted' => $plots->count(), 'not_plotted' => count($unplottedRows),
            'advance' => (int) ($countBy['advance'] ?? 0), 'on_time' => (int) ($countBy['on_time'] ?? 0), 'late' => (int) ($countBy['late'] ?? 0), 'excused' => (int) ($countBy['excused'] ?? 0),
            'ui' => array_values(array_filter([
                $this->tableCard('My plotted assessments: '.$period['label'], [
                    ['key' => 'date', 'label' => 'Date', 'format' => 'date'], ['key' => 'subject', 'label' => 'Subject'], ['key' => 'section', 'label' => 'Section'],
                    ['key' => 'assessment', 'label' => 'Assessment'], ['key' => 'result', 'label' => 'Result'],
                ], $plottedRows, null, 'Judged against the Wednesday 12 NN deadline', 'my-wat-plotted'),
                $unplottedRows ? $this->tableCard('Not plotted yet', [
                    ['key' => 'date', 'label' => 'Date', 'format' => 'date'], ['key' => 'subject', 'label' => 'Subject'], ['key' => 'section', 'label' => 'Section'], ['key' => 'assessment', 'label' => 'Assessment'],
                ], $unplottedRows, null, null, 'my-wat-unplotted') : null,
            ])),
        ];
    }
}
