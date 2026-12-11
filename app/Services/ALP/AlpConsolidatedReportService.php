<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpProgramCycle;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SWR-2026-0075: the consolidated ALP reports (BOT 163) — one row per club for a school year (Awards: one row per award).
 * Figures are computed from the ledger, rosters and attendance with grouped queries, never per-club loops over models.
 */
class AlpConsolidatedReportService
{
    public const TITLES = [
        'terminal' => 'Terminal Report',
        'accreditation' => 'Accreditation Documents',
        'attendance' => 'Attendance Infractions',
        'certificates' => 'Certificates of Completion',
        'financials' => 'Financials',
        'quarterly' => 'Quarterly Accomplishment Reports',
        'summary' => 'Summary Reports',
        'recognized' => 'List of Recognized ALP Programs',
        'awards' => 'Awards',
    ];

    private const QUARTERS = ['1st Quarter', '2nd Quarter', '3rd Quarter', '4th Quarter'];

    /** Permissions that see every club; anyone else sees only the clubs they advise or coordinate. */
    private const ELEVATED = ['alp.manage', 'alp.coordinate', 'alp.registrar-certify', 'alp.approve', 'alp.reports', 'alp.audit'];

    /** Cycles of the school year the user may see (advisers and club coordinators: their own clubs only). */
    public function cycles(User $user, ?int $schoolYearId): Collection
    {
        $elevated = $user->isSuperAdmin() || $user->hasAnyPermission(self::ELEVATED);

        return AlpProgramCycle::with(['program:id,code,name', 'adviser:id,name', 'coordinator:id,name'])
            ->where('school_year_id', $schoolYearId)
            ->when(! $elevated, fn ($q) => $q->where(fn ($s) => $s->where('adviser_id', $user->id)->orWhere('coordinator_id', $user->id)))
            ->get()
            ->sortBy(fn ($c) => $c->program?->name)
            ->values();
    }

    /** @return array{key:string,title:string,columns:array<int,array{key:string,label:string,numeric:bool}>,rows:array,totals:?array} */
    public function build(string $key, Collection $cycles): array
    {
        abort_unless(isset(self::TITLES[$key]), 404);
        [$columns, $rows, $sumKeys] = $this->{$key}($cycles);

        $totals = null;
        if ($sumKeys && $rows) {
            $totals = ['club' => 'Total'];
            foreach ($sumKeys as $sumKey) {
                $totals[$sumKey] = round(array_sum(array_column($rows, $sumKey)), 2);
            }
        }

        $report = ['key' => $key, 'title' => self::TITLES[$key], 'columns' => $columns, 'rows' => $rows, 'totals' => $totals];

        return $key === 'awards' ? $report + ['unit' => 'award', 'empty' => 'No awards recorded for this school year'] : $report;
    }

    /** SWR-2026-0085: every award of the school year's clubs, grouped by club, oldest first. */
    private function awards(Collection $cycles): array
    {
        $awards = DB::table('alp_awards')->whereIn('alp_program_cycle_id', $cycles->pluck('id'))
            ->orderBy('date_received')->orderBy('id')->get()->groupBy('alp_program_cycle_id');
        $named = fn (string $value, ?string $other) => $value === 'Other' && $other ? "Other: {$other}" : $value;

        $rows = $cycles->flatMap(fn ($c) => ($awards[$c->id] ?? collect())->map(fn ($a) => [
            'club' => $c->program?->name, 'date' => \Carbon\Carbon::parse($a->date_received)->format('M j, Y'), 'title' => $a->title,
            'classification' => $named($a->classification, $a->classification_other), 'placement' => $a->placement, 'level' => $a->level,
            'recipient' => $a->recipient, 'field' => $named($a->field, $a->field_other), 'awarding_body' => $a->awarding_body,
        ]))->values()->all();

        return [[
            $this->col('club', 'Club'), $this->col('date', 'Date received'), $this->col('title', 'Award title / event'),
            $this->col('classification', 'Classification'), $this->col('placement', 'Rank / placement'), $this->col('level', 'Level'),
            $this->col('recipient', 'Recipient'), $this->col('field', 'Field / discipline'), $this->col('awarding_body', 'Awarding body'),
        ], $rows, []];
    }

    private function col(string $key, string $label, bool $numeric = false): array
    {
        return ['key' => $key, 'label' => $label, 'numeric' => $numeric];
    }

    private function terminal(Collection $cycles): array
    {
        $ids = $cycles->pluck('id');
        $members = $this->countBy('alp_memberships', $ids, ['active', 'completed'], 'status');
        $completed = $this->countBy('alp_memberships', $ids, ['completed'], 'status');
        $issued = $this->countBy('alp_certificates', $ids, ['approved'], 'status');
        $att = $this->attendanceTotals($ids);
        $money = $this->money($ids);

        $rows = $cycles->map(fn ($c) => [
            'club' => $c->program?->name, 'status' => $this->label($c->status),
            'members' => $members[$c->id] ?? 0, 'completed' => $completed[$c->id] ?? 0,
            'attendance_rate' => $this->rate($att[$c->id] ?? []),
            'income' => $money[$c->id]['income'], 'expenses' => $money[$c->id]['expenses'],
            'balance' => $money[$c->id]['available'], 'certificates' => $issued[$c->id] ?? 0,
        ])->all();

        return [[
            $this->col('club', 'Club'), $this->col('status', 'Status'), $this->col('members', 'Members', true),
            $this->col('completed', 'Completed', true), $this->col('attendance_rate', 'Attendance %', true),
            $this->col('income', 'Income (₱)', true), $this->col('expenses', 'Expenses (₱)', true),
            $this->col('balance', 'Balance (₱)', true), $this->col('certificates', 'Certificates', true),
        ], $rows, ['members', 'completed', 'income', 'expenses', 'balance', 'certificates']];
    }

    private function accreditation(Collection $cycles): array
    {
        $docs = DB::table('alp_documents')->whereIn('alp_program_cycle_id', $cycles->pluck('id'))
            ->get(['alp_program_cycle_id', 'document_type', 'status'])
            ->groupBy('alp_program_cycle_id');

        $columns = [$this->col('club', 'Club'), $this->col('status', 'Status')];
        foreach (AlpComplianceService::REQUIRED_DOCUMENTS as $type => $meta) {
            $columns[] = $this->col($type, substr($meta['code'], -6).' '.$meta['label']);
        }

        $rows = $cycles->map(function ($c) use ($docs) {
            $row = ['club' => $c->program?->name, 'status' => $this->label($c->status)];
            $mine = ($docs[$c->id] ?? collect())->keyBy('document_type');
            foreach (AlpComplianceService::REQUIRED_DOCUMENTS as $type => $meta) {
                $row[$type] = isset($mine[$type]) ? $this->label($mine[$type]->status) : '—';
            }

            return $row;
        })->all();

        return [$columns, $rows, []];
    }

    private function attendance(Collection $cycles): array
    {
        $att = $this->attendanceTotals($cycles->pluck('id'));
        $infractors = DB::table('alp_attendance as a')
            ->join('alp_sessions as s', 's.id', '=', 'a.alp_session_id')
            ->whereIn('s.alp_program_cycle_id', $cycles->pluck('id'))
            ->whereIn('a.status', ['absent', 'tardy', 'cutting'])
            ->groupBy('s.alp_program_cycle_id')
            ->selectRaw('s.alp_program_cycle_id as cycle_id, COUNT(DISTINCT a.alp_membership_id) as members')
            ->pluck('members', 'cycle_id');

        $rows = $cycles->map(fn ($c) => [
            'club' => $c->program?->name, 'members' => (int) ($infractors[$c->id] ?? 0),
            'absent' => $att[$c->id]['absent'] ?? 0, 'tardy' => $att[$c->id]['tardy'] ?? 0, 'cutting' => $att[$c->id]['cutting'] ?? 0,
        ])->all();

        return [[
            $this->col('club', 'Club'), $this->col('members', 'Members with infractions', true), $this->col('absent', 'Absences', true),
            $this->col('tardy', 'Tardiness', true), $this->col('cutting', 'Cutting', true),
        ], $rows, ['members', 'absent', 'tardy', 'cutting']];
    }

    private function certificates(Collection $cycles): array
    {
        $ids = $cycles->pluck('id');
        $eligible = $this->countBy('alp_memberships', $ids, ['completed'], 'status');
        $issued = $this->countBy('alp_certificates', $ids, ['approved'], 'status');
        $pending = $this->countBy('alp_certificates', $ids, ['pending_coordinator', 'pending_cid'], 'status');
        $returned = $this->countBy('alp_certificates', $ids, ['returned'], 'status');

        $rows = $cycles->map(fn ($c) => [
            'club' => $c->program?->name, 'status' => $this->label($c->status), 'eligible' => $eligible[$c->id] ?? 0,
            'issued' => $issued[$c->id] ?? 0, 'pending' => $pending[$c->id] ?? 0, 'returned' => $returned[$c->id] ?? 0,
        ])->all();

        return [[
            $this->col('club', 'Club'), $this->col('status', 'Status'), $this->col('eligible', 'Completed members', true),
            $this->col('issued', 'Issued', true), $this->col('pending', 'Pending signature', true), $this->col('returned', 'Returned', true),
        ], $rows, ['eligible', 'issued', 'pending', 'returned']];
    }

    private function financials(Collection $cycles): array
    {
        $money = $this->money($cycles->pluck('id'));
        $rows = $cycles->map(fn ($c) => ['club' => $c->program?->name] + $money[$c->id])->all();

        return [[
            $this->col('club', 'Club'), $this->col('opening', 'Opening balance (₱)', true), $this->col('income', 'Income (₱)', true),
            $this->col('expenses', 'Expenses (₱)', true), $this->col('turnover', 'Turned over (₱)', true), $this->col('available', 'Available (₱)', true),
        ], $rows, ['opening', 'income', 'expenses', 'turnover', 'available']];
    }

    private function quarterly(Collection $cycles): array
    {
        $reports = DB::table('alp_reports')->whereIn('alp_program_cycle_id', $cycles->pluck('id'))
            ->where('report_type', 'accomplishment')->whereIn('period', self::QUARTERS)
            ->get(['alp_program_cycle_id', 'period', 'status'])->groupBy('alp_program_cycle_id');

        $rows = $cycles->map(function ($c) use ($reports) {
            $row = ['club' => $c->program?->name];
            $mine = ($reports[$c->id] ?? collect())->keyBy('period');
            foreach (self::QUARTERS as $i => $quarter) {
                $row['q'.($i + 1)] = isset($mine[$quarter]) ? $this->label($mine[$quarter]->status) : '—';
            }

            return $row;
        })->all();

        return [[
            $this->col('club', 'Club'), $this->col('q1', '1st Quarter'), $this->col('q2', '2nd Quarter'),
            $this->col('q3', '3rd Quarter'), $this->col('q4', '4th Quarter'),
        ], $rows, []];
    }

    private function summary(Collection $cycles): array
    {
        $ids = $cycles->pluck('id');
        $members = $this->countBy('alp_memberships', $ids, ['active', 'completed'], 'status');
        $sessions = DB::table('alp_sessions')->whereIn('alp_program_cycle_id', $ids)->groupBy('alp_program_cycle_id')
            ->selectRaw('alp_program_cycle_id as cycle_id, COUNT(*) as n')->pluck('n', 'cycle_id');
        $att = $this->attendanceTotals($ids);

        $rows = $cycles->map(fn ($c) => [
            'club' => $c->program?->name, 'members' => $members[$c->id] ?? 0, 'sessions' => (int) ($sessions[$c->id] ?? 0),
            'present' => $att[$c->id]['present'] ?? 0, 'absent' => $att[$c->id]['absent'] ?? 0, 'tardy' => $att[$c->id]['tardy'] ?? 0,
            'cutting' => $att[$c->id]['cutting'] ?? 0, 'excused' => $att[$c->id]['excused'] ?? 0, 'attendance_rate' => $this->rate($att[$c->id] ?? []),
        ])->all();

        return [[
            $this->col('club', 'Club'), $this->col('members', 'Members', true), $this->col('sessions', 'Sessions', true),
            $this->col('present', 'Present', true), $this->col('absent', 'Absent', true), $this->col('tardy', 'Tardy', true),
            $this->col('cutting', 'Cutting', true), $this->col('excused', 'Excused', true), $this->col('attendance_rate', 'Attendance %', true),
        ], $rows, ['members', 'sessions', 'present', 'absent', 'tardy', 'cutting', 'excused']];
    }

    /** Clubs recognized (accredited or closed) for the school year. */
    private function recognized(Collection $cycles): array
    {
        $recognized = $cycles->filter(fn ($c) => in_array($c->status, ['accredited', 'closed'], true))->values();
        $members = $this->countBy('alp_memberships', $recognized->pluck('id'), ['active', 'completed'], 'status');

        $rows = $recognized->map(fn ($c) => [
            'club' => $c->program?->name, 'code' => $c->program?->code, 'adviser' => $c->adviser?->name ?? '—',
            'coordinator' => $c->coordinator?->name ?? '—', 'accredited_on' => $c->accredited_at?->format('F j, Y') ?? '—',
            'members' => $members[$c->id] ?? 0,
        ])->all();

        return [[
            $this->col('club', 'Club'), $this->col('code', 'Code'), $this->col('adviser', 'Adviser'),
            $this->col('coordinator', 'Coordinator'), $this->col('accredited_on', 'Accredited on'), $this->col('members', 'Members', true),
        ], $rows, ['members']];
    }

    /** @return array<int,int> cycle id => row count, for the given statuses */
    private function countBy(string $table, Collection $cycleIds, array $statuses, string $column): array
    {
        return DB::table($table)->whereIn('alp_program_cycle_id', $cycleIds)->whereIn($column, $statuses)
            ->groupBy('alp_program_cycle_id')->selectRaw('alp_program_cycle_id as cycle_id, COUNT(*) as n')
            ->pluck('n', 'cycle_id')->map(fn ($n) => (int) $n)->all();
    }

    /** @return array<int,array<string,int>> cycle id => [present, absent, tardy, cutting, excused] */
    private function attendanceTotals(Collection $cycleIds): array
    {
        $out = [];
        DB::table('alp_attendance as a')->join('alp_sessions as s', 's.id', '=', 'a.alp_session_id')
            ->whereIn('s.alp_program_cycle_id', $cycleIds)
            ->groupBy('s.alp_program_cycle_id', 'a.status')
            ->selectRaw('s.alp_program_cycle_id as cycle_id, a.status, COUNT(*) as n')
            ->get()->each(function ($r) use (&$out) {
                $out[$r->cycle_id][$r->status] = (int) $r->n;
            });

        return $out;
    }

    /** Attendance % = (present + tardy) of the records that were not excused. */
    private function rate(array $totals): float
    {
        $counted = array_sum($totals) - ($totals['excused'] ?? 0);

        return $counted > 0 ? round((($totals['present'] ?? 0) + ($totals['tardy'] ?? 0)) / $counted * 100, 1) : 0.0;
    }

    /** @return array<int,array{opening:float,income:float,expenses:float,turnover:float,available:float}> every cycle present, zeros when no entries */
    private function money(Collection $cycleIds): array
    {
        $sums = [];
        DB::table('alp_financial_entries')->whereIn('alp_program_cycle_id', $cycleIds)
            ->groupBy('alp_program_cycle_id', 'entry_type')
            ->selectRaw('alp_program_cycle_id as cycle_id, entry_type, SUM(amount) as total')
            ->get()->each(function ($r) use (&$sums) {
                $sums[$r->cycle_id][$r->entry_type] = (float) $r->total;
            });

        $out = [];
        foreach ($cycleIds as $id) {
            $opening = $sums[$id]['opening_balance'] ?? 0.0;
            $income = $sums[$id]['income'] ?? 0.0;
            $expenses = $sums[$id]['expense'] ?? 0.0;
            $turnover = $sums[$id]['turnover'] ?? 0.0;
            $out[$id] = compact('opening', 'income', 'expenses', 'turnover') + ['available' => $opening + $income - $expenses - $turnover];
        }

        return $out;
    }

    private function label(?string $value): string
    {
        return ucwords(str_replace('_', ' ', (string) $value));
    }
}
