<?php

namespace App\Services\HR;

use App\Models\Division;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Read-side queries for the Leave Credit Ledger: the all-employee directory,
 * the org-wide transaction feed, and the per-employee Full Ledger.
 */
class LeaveCreditLedgerService
{
    public const TX_TYPES = [
        'INITIAL', 'ACCRUAL', 'DEDUCTION', 'ADJUSTMENT',
        'RESTORATION', 'MONETIZATION', 'CARRYOVER', 'FORFEITURE',
    ];

    public const CATEGORIES = [
        'Plantilla Teaching', 'Plantilla Non-Teaching', 'COS Teaching', 'COS Non Teaching',
    ];

    public const NO_CATEGORY = '__none';

    /** Balance at or below this counts as "low" (matches the colour thresholds in the UI). */
    public const LOW_BALANCE = 5;

    private const TEACHING_CATEGORIES = ['Plantilla Teaching', 'COS Teaching'];

    /** COS personnel are not entitled to leave credits. */
    private const COS_CATEGORIES = ['COS Teaching', 'COS Non Teaching'];

    /** Categories never expected to hold a VL/SL record — excluded from "No record". */
    private const NO_RECORD_EXEMPT = ['Plantilla Teaching', 'COS Teaching', 'COS Non Teaching'];

    private const SORT_COLUMNS = [
        'name'     => 'users.name',
        'vl'       => 'cs.vl_balance',
        'sl'       => 'cs.sl_balance',
        'used'     => 'cs.used_total',
        'last_tx'  => 'lt.last_tx_at',
        'category' => 'users.emp_category',
    ];

    public function __construct(private LeaveCreditService $credits)
    {
    }

    /** Validation rules shared by the directory and the per-employee ledger. */
    public static function rules(): array
    {
        return [
            'tab'              => ['nullable', 'in:employees,transactions'],
            'q'                => ['nullable', 'string', 'max:100'],
            'year'             => ['nullable', 'regex:/^(all|\d{4})$/'],
            'leave_type_id'    => ['nullable', 'integer', 'exists:leave_types,id'],
            'emp_category'     => ['nullable', Rule::in([...self::CATEGORIES, self::NO_CATEGORY])],
            'division_id'      => ['nullable', 'integer'],
            'office_id'        => ['nullable', 'integer'],
            'balance_status'   => ['nullable', 'in:low,zero,none'],
            'include_inactive' => ['nullable', 'boolean'],
            'sort'             => ['nullable', Rule::in(array_keys(self::SORT_COLUMNS))],
            'dir'              => ['nullable', 'in:asc,desc'],
            'type'             => ['nullable', Rule::in(self::TX_TYPES)],
            'date_from'        => ['nullable', 'date'],
            'date_to'          => ['nullable', 'date'],
            'page'             => ['nullable', 'integer', 'min:1'],
        ];
    }

    // ── Directory page (Employees / All Transactions tabs) ────────────────────

    public function directoryPage(array $f): array
    {
        $tab  = $f['tab'] ?? 'employees';
        $year = $this->directoryYear($f);

        $props = [
            'tab'          => $tab,
            'year'         => $year,
            'filters'      => $this->echoFilters($f, $tab, $year),
            'employees'    => null,
            'kpis'         => null,
            'transactions' => null,
            'summary'      => null,
            'leaveTypes'   => LeaveType::where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'name']),
            'divisions'    => Division::where('status', 'active')->orderBy('acronym')->get(['id', 'acronym', 'division_name']),
            'offices'      => Office::orderBy('name')->get(['id', 'name', 'division_id']),
            'categories'   => self::CATEGORIES,
            'txTypes'      => self::TX_TYPES,
            'years'        => $this->years(),
            'lowThreshold' => self::LOW_BALANCE,
        ];

        if ($tab === 'transactions') {
            ['transactions' => $props['transactions'], 'summary' => $props['summary']]
                = $this->transactions($f, $year);
        } else {
            $query = $this->directoryQuery($f, $year);

            $props['kpis']      = $this->kpis($query, $f);
            $props['employees'] = $this->directoryRows($query, $f);
        }

        return $props;
    }

    /** Balance columns are per-year, so "all years" falls back to the current year here. */
    private function directoryYear(array $f): int
    {
        $year = $f['year'] ?? null;

        return ($year === null || $year === 'all') ? now()->year : (int) $year;
    }

    private function echoFilters(array $f, string $tab, int $year): array
    {
        return [
            'tab'              => $tab,
            'q'                => $f['q'] ?? '',
            'year'             => $year,
            'leave_type_id'    => $f['leave_type_id'] ?? '',
            'emp_category'     => $f['emp_category'] ?? '',
            'division_id'      => $f['division_id'] ?? '',
            'office_id'        => $f['office_id'] ?? '',
            'balance_status'   => $f['balance_status'] ?? '',
            'include_inactive' => (bool) ($f['include_inactive'] ?? false),
            'type'             => $f['type'] ?? '',
            'date_from'        => $f['date_from'] ?? '',
            'date_to'          => $f['date_to'] ?? '',
            'sort'             => $f['sort'] ?? 'name',
            'dir'              => $f['dir'] ?? 'asc',
        ];
    }

    // ── Employee directory ────────────────────────────────────────────────────

    private function directoryQuery(array $f, int $year): Builder
    {
        $ids     = LeaveType::whereIn('code', ['VL', 'SL', 'CTO'])->pluck('id', 'code');
        $focusId = isset($f['leave_type_id']) ? (int) $f['leave_type_id'] : null;

        $creditSql      = 'user_id,
            SUM(CASE WHEN leave_type_id = ? THEN balance END) AS vl_balance,
            SUM(CASE WHEN leave_type_id = ? THEN balance END) AS sl_balance,
            SUM(CASE WHEN leave_type_id = ? THEN balance END) AS cto_balance,
            SUM(used) AS used_total,
            COUNT(*)  AS record_count';
        $creditBindings = [$ids['VL'] ?? 0, $ids['SL'] ?? 0, $ids['CTO'] ?? 0];

        if ($focusId) {
            $creditSql       .= ', SUM(CASE WHEN leave_type_id = ? THEN balance END) AS focus_balance';
            $creditBindings[] = $focusId;
        }

        $credits = DB::table('leave_credits')
            ->where('year', $year)
            ->selectRaw($creditSql, $creditBindings)
            ->groupBy('user_id');

        $service = ServiceCreditRecord::active()
            ->selectRaw('user_id, SUM(days_equivalent) AS sc_balance')
            ->groupBy('user_id');

        $lastTx = DB::table('leave_credit_transactions')
            ->where('year', $year)
            ->selectRaw('user_id, MAX(created_at) AS last_tx_at')
            ->groupBy('user_id');

        $query = User::employees()
            ->leftJoin('divisions', 'divisions.id', '=', 'users.division_id')
            ->leftJoin('offices', 'offices.id', '=', 'users.office_id')
            ->leftJoinSub($credits, 'cs', 'cs.user_id', '=', 'users.id')
            ->leftJoinSub($service, 'sc', 'sc.user_id', '=', 'users.id')
            ->leftJoinSub($lastTx, 'lt', 'lt.user_id', '=', 'users.id')
            ->select([
                'users.id', 'users.name', 'users.badge_id', 'users.position',
                'users.emp_category', 'users.status',
                'divisions.acronym as division_acronym',
                'divisions.division_name as division_name',
                'offices.name as office_name',
                'cs.vl_balance', 'cs.sl_balance', 'cs.cto_balance',
                'cs.used_total', 'cs.record_count',
                'sc.sc_balance', 'lt.last_tx_at',
            ]);

        if ($focusId) {
            $query->addSelect('cs.focus_balance');
        }

        if (empty($f['include_inactive'])) {
            $query->where(fn ($q) => $q->whereNull('users.status')->orWhere('users.status', '<>', 'inactive'));
        }

        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%'.$this->escapeLike($q).'%';
            $query->where(fn ($w) => $w
                ->where('users.name', 'like', $like)
                ->orWhere('users.badge_id', 'like', $like)
                ->orWhere('users.position', 'like', $like));
        }

        if (($f['emp_category'] ?? '') === self::NO_CATEGORY) {
            $query->where(fn ($w) => $w->whereNull('users.emp_category')->orWhere('users.emp_category', ''));
        } elseif (! empty($f['emp_category'])) {
            $query->where('users.emp_category', $f['emp_category']);
        }

        if (! empty($f['division_id'])) {
            $query->where('users.division_id', $f['division_id']);
        }
        if (! empty($f['office_id'])) {
            $query->where('users.office_id', $f['office_id']);
        }

        $this->applyBalanceStatus($query, $f['balance_status'] ?? null, $focusId ? ['cs.focus_balance'] : ['cs.vl_balance', 'cs.sl_balance']);

        return $query;
    }

    private function applyBalanceStatus(Builder $query, ?string $status, array $cols): void
    {
        match ($status) {
            'low'   => $query->whereRaw('('.implode(' OR ', array_map(fn ($c) => "($c > 0 AND $c <= ".self::LOW_BALANCE.')', $cols)).')'),
            'zero'  => $query->whereRaw('('.implode(' OR ', array_map(fn ($c) => "($c IS NOT NULL AND $c <= 0)", $cols)).')'),
            'none'  => $query->whereRaw($this->noRecordSql('cs.record_count', 'users.emp_category'), self::NO_RECORD_EXEMPT),
            default => null,
        };
    }

    /**
     * "No record" = no leave_credits row for the year on someone who is expected
     * to have one. Teaching staff (Service Credits instead of VL/SL) and COS personnel
     * (not entitled) are exempt;
     * a missing/blank category is always flagged since it silently blocks accrual.
     */
    private function noRecordSql(string $recordCol, string $categoryCol): string
    {
        return "($recordCol IS NULL AND ($categoryCol IS NULL OR $categoryCol = '' OR $categoryCol NOT IN (?, ?, ?)))";
    }

    private function directoryRows(Builder $query, array $f)
    {
        $sort = self::SORT_COLUMNS[$f['sort'] ?? 'name'];
        $dir  = ($f['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        $rows = (clone $query);
        if ($sort !== 'users.name') {
            $rows->orderByRaw("$sort IS NULL");   // nulls last in either direction
        }
        $rows->orderBy($sort, $dir);
        if ($sort !== 'users.name') {
            $rows->orderBy('users.name');
        }

        $hasFocus = ! empty($f['leave_type_id']);

        return $rows->paginate(25)->withQueryString()->through(function ($u) use ($hasFocus) {
            $num = fn ($v) => $v === null ? null : round((float) $v, 4);
            $vl  = $num($u->vl_balance);
            $sl  = $num($u->sl_balance);
            $sc  = (float) ($u->sc_balance ?? 0);

            return [
                'id'            => $u->id,
                'name'          => $u->name,
                'badge_id'      => $u->badge_id,
                'position'      => $u->position,
                'emp_category'  => $u->emp_category,
                'status'        => $u->status,
                'division'      => $u->division_acronym ?: $u->division_name,
                'office_name'   => $u->office_name,
                'vl_balance'    => $vl,
                'sl_balance'    => $sl,
                'cto_balance'   => $num($u->cto_balance),
                'sc_balance'    => round($sc, 4),
                'focus_balance' => $hasFocus ? $num($u->focus_balance) : null,
                'used_total'    => $num($u->used_total),
                'has_record'    => $u->record_count !== null,
                'last_tx_at'    => $u->last_tx_at,
                'is_teaching'   => in_array($u->emp_category, self::TEACHING_CATEGORIES, true),
                'is_cos'        => in_array($u->emp_category, self::COS_CATEGORIES, true),
                'balance_state' => $this->balanceState($u, $vl, $sl, $sc, $hasFocus ? $num($u->focus_balance) : null),
            ];
        });
    }

    private function balanceState($u, ?float $vl, ?float $sl, float $sc, ?float $focus): string
    {
        if (in_array($u->emp_category, self::COS_CATEGORIES, true)) {
            return 'not_entitled';
        }

        $values = array_filter($focus !== null ? [$focus] : [$vl, $sl], fn ($v) => $v !== null);

        if ($values) {
            $min = min($values);

            return $min <= 0 ? 'zero' : ($min <= self::LOW_BALANCE ? 'low' : 'ok');
        }
        if ($sc > 0) {
            return 'service';
        }
        $teaching = in_array($u->emp_category, self::TEACHING_CATEGORIES, true);

        return ($u->record_count === null && ! $teaching) ? 'none' : 'na';
    }

    /** Hero-card aggregates over the same filtered set the table shows. */
    private function kpis(Builder $query, array $f): array
    {
        $cols = ! empty($f['leave_type_id']) ? ['focus_balance'] : ['vl_balance', 'sl_balance'];
        $low  = implode(' OR ', array_map(fn ($c) => "($c IS NOT NULL AND $c <= ".self::LOW_BALANCE.')', $cols));

        $agg = DB::query()
            ->fromSub($query->clone()->toBase()->reorder(), 'd')
            ->selectRaw(
                'COUNT(*) AS employees,
                 COALESCE(SUM(vl_balance), 0) AS vl_total,
                 COALESCE(SUM(sl_balance), 0) AS sl_total,
                 COALESCE(SUM(used_total), 0) AS used_total,
                 COALESCE(SUM(CASE WHEN '.$low.' THEN 1 ELSE 0 END), 0) AS low,
                 COALESCE(SUM(CASE WHEN '.$this->noRecordSql('record_count', 'emp_category').' THEN 1 ELSE 0 END), 0) AS none',
                self::NO_RECORD_EXEMPT
            )
            ->first();

        return [
            'employees'  => (int) $agg->employees,
            'vl_total'   => round((float) $agg->vl_total, 4),
            'sl_total'   => round((float) $agg->sl_total, 4),
            'used_total' => round((float) $agg->used_total, 4),
            'low'        => (int) $agg->low,
            'none'       => (int) $agg->none,
        ];
    }

    // ── Transactions (org-wide feed + per-employee ledger) ────────────────────

    /**
     * @return array{transactions: \Illuminate\Contracts\Pagination\LengthAwarePaginator, summary: \Illuminate\Support\Collection}
     */
    public function transactions(array $f, ?int $year, ?int $userId = null): array
    {
        $base = $this->transactionQuery($f, $year, $userId);

        $summary = (clone $base)
            ->reorder()
            ->selectRaw('type, COUNT(*) AS count, SUM(amount) AS total_amount')
            ->groupBy('type')
            ->get()
            ->sortBy(fn ($row) => array_search($row->type, self::TX_TYPES, true))
            ->values();

        $transactions = $base
            ->with(['user:id,name,badge_id', 'leaveType:id,code,name', 'recorder:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString();

        $transactions->getCollection()->each(function (LeaveCreditTransaction $tx) {
            $tx->setAttribute(
                'leave_application_id',
                $tx->referenceable_type === LeaveApplication::class ? $tx->referenceable_id : null,
            );
        });

        return ['transactions' => $transactions, 'summary' => $summary];
    }

    private function transactionQuery(array $f, ?int $year, ?int $userId): Builder
    {
        $query = LeaveCreditTransaction::query()
            ->when($year, fn ($q) => $q->where('year', $year))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when(! empty($f['leave_type_id']), fn ($q) => $q->where('leave_type_id', $f['leave_type_id']))
            ->when(! empty($f['type']), fn ($q) => $q->where('type', $f['type']))
            ->when(! empty($f['date_from']), fn ($q) => $q->whereDate('created_at', '>=', $f['date_from']))
            ->when(! empty($f['date_to']), fn ($q) => $q->whereDate('created_at', '<=', $f['date_to']));

        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%'.$this->escapeLike($q).'%';
            $query->where(function ($w) use ($like, $userId) {
                $w->where('remarks', 'like', $like);
                if (! $userId) {
                    $w->orWhereHas('user', fn ($u) => $u
                        ->where('name', 'like', $like)
                        ->orWhere('badge_id', 'like', $like));
                }
            });
        }

        return $query;
    }

    // ── Full Ledger (one employee) ────────────────────────────────────────────

    public function employeeLedger(User $user, array $f): array
    {
        $yearInput = $f['year'] ?? null;
        $isAll     = $yearInput === 'all';
        $year      = $isAll ? null : (int) ($yearInput ?: now()->year);

        ['transactions' => $transactions, 'summary' => $summary] = $this->transactions($f, $year, $user->id);

        $balanceYear = $year ?? now()->year;

        return [
            'employee'       => $user->only('id', 'name', 'badge_id', 'position', 'emp_category'),
            'org'            => $this->orgLabels($user),
            'transactions'   => $transactions,
            'summary'        => $summary,
            'balances'       => $this->credits->getEmployeeLeaveBalance($user->id, $balanceYear),
            'balanceYear'    => $balanceYear,
            'serviceCredits' => $this->serviceCredits($user),
            'year'           => $isAll ? 'all' : $year,
            'years'          => $this->years(),
            'leaveTypes'     => LeaveType::where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'name']),
            'txTypes'        => self::TX_TYPES,
            'filters'        => [
                'q'             => $f['q'] ?? '',
                'leave_type_id' => $f['leave_type_id'] ?? '',
                'type'          => $f['type'] ?? '',
                'date_from'     => $f['date_from'] ?? '',
                'date_to'       => $f['date_to'] ?? '',
            ],
            'lowThreshold'   => self::LOW_BALANCE,
        ];
    }

    /** Division/office labels via explicit lookups — `$user->office` is shadowed by a legacy column. */
    private function orgLabels(User $user): array
    {
        $division = $user->division_id ? Division::find($user->division_id, ['acronym', 'division_name']) : null;
        $office   = $user->office_id ? Office::find($user->office_id, ['name']) : null;

        return [
            'division' => $division?->acronym ?: $division?->division_name,
            'office'   => $office?->name,
        ];
    }

    private function serviceCredits(User $user): array
    {
        $today = now()->toDateString();

        return ServiceCreditRecord::with('approver:id,name')
            ->where('user_id', $user->id)
            ->orderByDesc('service_date')
            ->get()
            ->map(fn (ServiceCreditRecord $r) => [
                'id'                   => $r->id,
                'service_date'         => $r->service_date?->format('Y-m-d'),
                'service_type'         => $r->service_type,
                'hours_rendered'       => (float) $r->hours_rendered,
                'days_equivalent'      => (float) $r->days_equivalent,
                'status'               => ($r->status === 'approved' && $r->expires_at && $r->expires_at->format('Y-m-d') < $today)
                    ? 'expired' : $r->status,
                'expires_at'           => $r->expires_at?->format('Y-m-d'),
                'approver'             => $r->approver?->name,
                'leave_application_id' => $r->leave_application_id,
                'remarks'              => $r->remarks,
            ])
            ->all();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Every year that has data, newest first (always includes the current year). */
    public function years(): array
    {
        $dataYears = array_filter([
            (int) LeaveCredit::min('year'),
            (int) LeaveCreditTransaction::min('year'),
        ]);

        $min = min([now()->year - 1, ...$dataYears]);
        $max = max(now()->year, (int) LeaveCredit::max('year'), (int) LeaveCreditTransaction::max('year'));

        return range($max, $min);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
