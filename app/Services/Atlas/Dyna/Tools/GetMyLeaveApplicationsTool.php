<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Carbon;

/** The signed-in person's own leave applications and where each stands. */
class GetMyLeaveApplicationsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 15;

    public function name(): string { return 'get_my_leave_applications'; }

    public function description(): string
    {
        return "Lists the user's OWN leave applications, newest first, with dates, days and status (pending, HR verified, forwarded, "
             . 'approved, rejected...), plus a count per status. Use it for "where is my leave", "did my leave get approved". '
             . 'Optional filter by status or year. It only ever shows the signed-in person.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'description' => 'Only this status, for example approved or pending.'],
                'year' => ['type' => 'integer', 'description' => 'Only leave starting in this year.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $base = LeaveApplication::where('user_id', $user->id);
        if (! empty($input['year'])) {
            $base->whereYear('date_from', (int) $input['year']);
        }

        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        $query = (clone $base)->with('leaveType');
        if (! empty($input['status'])) {
            $query->where('status', strtolower(trim((string) $input['status'])));
        }
        $apps = $query->orderByDesc('date_from')->orderByDesc('id')->limit(self::LIMIT)->get();

        if ($apps->isEmpty()) {
            return ['note' => 'No leave applications found for those filters.', 'count_by_status' => $counts];
        }

        $rows = $apps->map(fn (LeaveApplication $a) => [
            'control_no' => $a->control_no,
            'type' => $a->leaveType?->name ?? '—',
            'from' => Carbon::parse($a->date_from)->format('Y-m-d'),
            'to' => Carbon::parse($a->date_to)->format('Y-m-d'),
            'days' => $this->days($a->days_applied),
            'status' => ucfirst(str_replace('_', ' ', (string) $a->status)),
        ])->all();

        return [
            'count_by_status' => $counts,
            'showing' => count($rows),
            'definition' => 'Pending = waiting for HR; HR verified / Forwarded = moving through the Division Chief; Approved = final approval by the Campus Director. Showing up to '.self::LIMIT.' newest.',
            'ui' => [$this->tableCard('My leave applications', [
                ['key' => 'control_no', 'label' => 'Control no.'],
                ['key' => 'type', 'label' => 'Leave type'],
                ['key' => 'from', 'label' => 'From', 'format' => 'date'],
                ['key' => 'to', 'label' => 'To', 'format' => 'date'],
                ['key' => 'days', 'label' => 'Days', 'format' => 'number'],
                ['key' => 'status', 'label' => 'Status'],
            ], $rows, null, 'Newest first', 'my-leave-applications')],
        ];
    }
}
