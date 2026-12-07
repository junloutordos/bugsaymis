<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use App\Services\HR\DtrSubmissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The signed-in person's own DTR for a month: attendance counts, lates, undertime, problem days and submission status. */
class GetMyDtrSummaryTool implements DynaTool
{
    use BuildsCards;

    public function name(): string { return 'get_my_dtr_summary'; }

    public function description(): string
    {
        return "Summarises the user's OWN daily time record for a month: days present, absent and on leave, total late and undertime "
             . 'minutes, the days with a problem, and whether the DTR period is due or submitted. Use it for "my DTR", "how many '
             . 'lates do I have", "was I absent". It only ever shows the signed-in person.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['month' => ['type' => 'string', 'description' => 'Month as YYYY-MM. Default: this month.']],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $month = trim((string) ($input['month'] ?? now('Asia/Manila')->format('Y-m')));
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return ['error' => 'Give the month as YYYY-MM, for example 2026-11.'];
        }

        $start = Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Manila')->startOfDay();
        $end = $start->copy()->endOfMonth();
        $today = now('Asia/Manila')->toDateString();
        $label = $start->format('F Y');

        // Future days can hold placeholder rows; only days up to today are real attendance.
        $rows = DB::table('dtr_records')->where('user_id', $user->id)->whereBetween('work_date', [$start->toDateString(), min($end->toDateString(), $today)])->orderBy('work_date')->get();

        if ($rows->isEmpty()) {
            return ['month' => $label, 'note' => "No DTR records for {$label} yet.", 'submission' => $this->submission($user)];
        }

        $present = $rows->whereIn('attendance_status', ['present', 'wfh', 'half_day', 'on_official_business', 'on_study_leave'])->count();
        $absent = $rows->where('attendance_status', 'absent')->where('day_type', 'regular')->count();
        $leave = $rows->where('attendance_status', 'on_leave')->count();
        $late = (int) $rows->sum('late_minutes');
        $under = (int) $rows->sum('undertime_minutes');

        $problems = $rows->filter(fn ($r) => $r->late_minutes > 0 || $r->undertime_minutes > 0 || ($r->attendance_status === 'absent' && $r->day_type === 'regular'))
            ->take(20)->map(fn ($r) => [
                'date' => Carbon::parse($r->work_date)->format('Y-m-d'),
                'status' => ucfirst(str_replace('_', ' ', (string) $r->attendance_status)),
                'late' => (int) $r->late_minutes,
                'undertime' => (int) $r->undertime_minutes,
            ])->values()->all();

        $cards = [$this->metricsCard([
            ['label' => 'Days present', 'value' => (string) $present, 'hint' => $label],
            ['label' => 'Days absent', 'value' => (string) $absent],
            ['label' => 'Late (minutes)', 'value' => (string) $late],
            ['label' => 'Undertime (minutes)', 'value' => (string) $under],
            ['label' => 'On leave', 'value' => (string) $leave, 'hint' => 'days'],
        ])];
        if ($problems) {
            $cards[] = $this->tableCard("Days to check, {$label}", [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'late', 'label' => 'Late (min)', 'format' => 'number'],
                ['key' => 'undertime', 'label' => 'Undertime (min)', 'format' => 'number'],
            ], $problems, null, 'Days with lates, undertime or an unexcused absence', "dtr-problem-days-{$month}");
        }

        return [
            'month' => $label,
            'days_present' => $present,
            'days_absent' => $absent,
            'days_on_leave' => $leave,
            'late_minutes' => $late,
            'undertime_minutes' => $under,
            'submission' => $this->submission($user),
            'definition' => 'Present counts regular days with attendance, work from home, half days and official business. Absent counts regular working days with no attendance and no leave. Holidays and weekends are not counted. Only days up to today are included.',
            'ui' => $cards,
        ];
    }

    private function submission(User $user): ?array
    {
        try {
            $service = app(DtrSubmissionService::class);
            $period = $service->nextPeriod($user);
            if (! $period) {
                return null;
            }

            return [
                'next_period_from' => Carbon::parse($period['from'])->toDateString(),
                'due_date' => Carbon::parse($service->dueDate($user))->toDateString(),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
