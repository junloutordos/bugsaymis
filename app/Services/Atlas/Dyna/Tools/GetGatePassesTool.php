<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Facades\DB;

/**
 * Gate passes by the Gate Pass page's own rules: every pass for the Administrator, OCD and HR (gatepass force-cancel permission);
 * everyone else their own, and a Division Chief also their division's passes that are still pending or have a cancellation awaiting them.
 */
class GetGatePassesTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_gate_passes'; }

    public function description(): string
    {
        return 'Lists gate passes (control number, employee, type, date, destination, purpose, time out and in, status such as Pending, '
             . 'Approved or Declined, time consumed), newest first, with counts by status. Defaults to the last 30 days. Same visibility as the Gate '
             . 'Pass page: the Administrator, OCD and HR see all; a Division Chief sees their own plus their division\'s pending passes; everyone else '
             . 'their own. Narrow by status, one employee (name in any order) or a date range. Use status Pending for passes waiting for approval.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'status' => ['type' => 'string'], 'employee' => ['type' => 'string'],
            'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'], 'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        foreach (['from', 'to'] as $k) {
            if (! empty($input[$k]) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $input[$k])) {
                return ['error' => 'I could not read that date. Use YYYY-MM-DD.'];
            }
        }
        $from = $input['from'] ?? now()->subDays(30)->toDateString();
        $to = $input['to'] ?? now()->addDays(30)->toDateString();

        $level = app(DynaScope::class)->level($user, 'hr.gatepass.cancel.force');
        $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id')->all();

        $query = GatePass::query()
            ->leftJoin('users', DB::raw('CAST(users.badge_id AS CHAR)'), '=', DB::raw('CAST(gatepass.badgeNumber AS CHAR)'))
            ->whereBetween('gatepass.gatepass_date', [$from, $to]);

        if ($level !== DynaScope::ALL) {
            $badge = (string) ($user->badge_id ?? '');
            $query->where(function ($q) use ($badge, $divisionIds) {
                $q->whereRaw('CAST(gatepass.badgeNumber AS CHAR) = ?', [$badge === '' ? '__none__' : $badge]);
                if ($divisionIds) {
                    $q->orWhere(fn ($d) => $d->whereIn('users.division_id', $divisionIds)
                        ->where(fn ($s) => $s->where('gatepass.status', 'Pending')->orWhere('gatepass.cancellation_status', 'Pending')));
                }
            });
        }
        $showingFor = $level === DynaScope::ALL ? 'all employees' : ($divisionIds ? 'your passes and your division\'s pending passes' : 'your own passes');

        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee'], 'hr.gatepass.cancel.force');
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }
            $query->whereRaw('CAST(gatepass.badgeNumber AS CHAR) = ?', [(string) $found['user']->badge_id]);
        }

        $counts = (clone $query)->selectRaw('gatepass.status as s, count(*) c')->groupBy('gatepass.status')->pluck('c', 's')->map(fn ($c) => (int) $c)->all();
        if (! empty($input['status'])) {
            $query->where('gatepass.status', (string) $input['status']);
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            return ['total' => 0, 'showing_for' => $showingFor, 'note' => "No gate passes match for {$showingFor} between {$from} and {$to}."];
        }

        $rows = (clone $query)->orderByDesc('gatepass.id')->limit(self::LIMIT)->get([
            'gatepass.controlno', 'users.name as employee', 'gatepass.gatepass_type', 'gatepass.gatepass_date', 'gatepass.destination', 'gatepass.purpose',
            'gatepass.gatepass_timeout', 'gatepass.gatepass_timein', 'gatepass.status', 'gatepass.time_consumed',
        ])->map(fn ($g) => [
            'control_no' => $g->controlno, 'employee' => $g->employee ?? '—', 'type' => $g->gatepass_type, 'date' => (string) $g->gatepass_date, 'destination' => $g->destination,
            'purpose' => $g->purpose, 'out' => $g->gatepass_timeout, 'in' => $g->gatepass_timein, 'status' => $g->status, 'consumed' => $g->time_consumed ?: '—',
        ])->all();

        return [
            'showing_for' => $showingFor, 'from' => $from, 'to' => $to, 'total' => $total, 'count_by_status' => $counts, 'showing' => count($rows),
            'ui' => [$this->tableCard('Gate passes, '.$from.' to '.$to.' ('.$showingFor.')', [
                ['key' => 'control_no', 'label' => 'Control no.'], ['key' => 'employee', 'label' => 'Employee'], ['key' => 'type', 'label' => 'Type'], ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'destination', 'label' => 'Destination'], ['key' => 'purpose', 'label' => 'Purpose'], ['key' => 'out', 'label' => 'Out'], ['key' => 'in', 'label' => 'In'],
                ['key' => 'status', 'label' => 'Status'], ['key' => 'consumed', 'label' => 'Consumed'],
            ], $rows, null, $total > self::LIMIT ? 'Newest '.self::LIMIT.' of '.$total.'.' : 'Newest first', 'gate-passes')],
        ];
    }
}
