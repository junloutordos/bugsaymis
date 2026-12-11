<?php

namespace App\Services\HR;

use App\Models\GatePass;
use App\Models\HR\DtrPrintRelease;
use App\Models\HR\GatePassReturnReminder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The one answer to "which gate passes have not come back?", worked out live from the gatepass table.
 * A pass is back once its actual time out is recorded, or once HR marks it not used / waived.
 * The report, reminders, DTR print block and employee banners all ask here.
 */
class GatePassReturnService
{
    private const CATEGORIES = [
        'Plantilla Teaching'     => ['Plantilla Teaching'],
        'Plantilla Non-Teaching' => ['Plantilla Non-Teaching'],
        'COS Teaching'           => ['COS Teaching'],
        'COS Non Teaching'       => ['COS Non Teaching'],
        'plantilla'              => ['Plantilla Teaching', 'Plantilla Non-Teaching'],
        'non_plantilla'          => ['COS Teaching', 'COS Non Teaching'],
    ];

    /** @var array<string, Collection> holiday calendar per employee category and range */
    private array $holidays = [];

    public function __construct(private GatePassReturnSettings $settings) {}

    public function isReturned(object $pass): bool
    {
        return trim((string) ($pass->actual_timeout ?? '')) !== '';
    }

    /**
     * Unreturned passes dated within [$from, $to] and before today, oldest first. `overdue` means the grace
     * period is over; only overdue passes are reminded about or hold a DTR.
     */
    public function outstanding(string $from, string $to, ?array $userIds = null, ?Carbon $asOf = null): Collection
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();
        $grace = (int) $this->settings->all()['grace_days'];

        return $this->passes($from, $to, $userIds, $asOf)
            ->filter(fn (array $p) => ! $this->isReturned($p['model']) && ! $p['model']->return_resolution)
            ->map(function (array $p) use ($asOf, $grace) {
                $days = $this->workingDaysSince($p['date'], $asOf, $p['user']->emp_category);

                return $this->shape($p) + ['working_days' => $days, 'overdue' => $days > $grace];
            })
            ->sortBy([['date', 'asc'], ['gatepass_id', 'asc']])
            ->values();
    }

    /** The overdue passes that hold this employee's DTR for the period. Empty while the block is off. */
    public function blockingFor(User $user, string $from, string $to): Collection
    {
        return $this->blockingForMany(collect([$user]), $from, $to)->get($user->id, collect());
    }

    /**
     * blockingFor() for a whole batch with the same handful of queries.
     *
     * @return Collection<int, Collection> held passes keyed by user id; employees with none are absent
     */
    public function blockingForMany(Collection $users, string $from, string $to): Collection
    {
        $settings = $this->settings->all();
        if (! $settings['block_enabled'] || ! $settings['tracking_from'] || $users->isEmpty()) {
            return collect();
        }

        $from = max($from, $settings['tracking_from']);
        if ($from > $to) {
            return collect();
        }

        $ids = $users->pluck('id')->all();
        $released = DtrPrintRelease::whereIn('user_id', $ids)->get()->flatMap->gatepass_ids->all();

        return $this->outstanding($from, $to, $ids)
            ->filter(fn (array $p) => $p['overdue'] && ! in_array($p['gatepass_id'], $released))
            ->values()
            ->groupBy('user_id');
    }

    /**
     * The employee's own warning: overdue passes since HR's start date. Null when there is nothing to say.
     *
     * @return array{passes: list<array>, holds_dtr: bool}|null
     */
    public function noticeFor(User $user): ?array
    {
        $settings = $this->settings->all();
        if (! $settings['tracking_from']) {
            return null;
        }

        $passes = $this->outstanding($settings['tracking_from'], now()->toDateString(), [$user->id])
            ->where('overdue', true)->values();

        return $passes->isEmpty() ? null : ['passes' => $passes->all(), 'holds_dtr' => (bool) $settings['block_enabled']];
    }

    /**
     * @param  array{from: string, to: string, category?: ?string, division_id?: ?int, search?: ?string}  $filters
     * @return array{employees: Collection, resolved: Collection, stats: array{passes: int, employees: int, over_seven: int, return_rate: ?float}}
     */
    public function report(array $filters): array
    {
        $users = $this->filteredUsers($filters);
        $ids = $users === null ? null : $users->all();
        $asOf = now()->startOfDay();

        $outstanding = $this->outstanding($filters['from'], $filters['to'], $ids, $asOf);
        $all = $this->passes($filters['from'], $filters['to'], $ids, $asOf);
        $returned = $all->filter(fn (array $p) => $this->isReturned($p['model']))->count();
        $total = $returned + $outstanding->count();

        $people = User::with('division')->whereIn('id', $outstanding->pluck('user_id')->unique())->get()->keyBy('id');
        $lastReminded = GatePassReturnReminder::whereIn('user_id', $people->keys())
            ->where('kind', '<>', 'blocked_print')
            ->selectRaw('user_id, MAX(sent_on) as last_on')->groupBy('user_id')
            ->pluck('last_on', 'user_id');
        $released = DtrPrintRelease::whereIn('user_id', $people->keys())->get()->groupBy('user_id')
            ->map(fn (Collection $rows) => $rows->flatMap->gatepass_ids->all());

        $employees = $outstanding->groupBy('user_id')->map(function (Collection $passes, $userId) use ($people, $lastReminded, $released) {
            $user = $people[$userId];
            $ids = $released->get($userId, []);

            return [
                'user_id'       => (int) $userId,
                'name'          => $user->name,
                'position'      => $user->position,
                'category'      => $user->emp_category,
                'division'      => $user->division?->division_name,
                'count'         => $passes->count(),
                'overdue_count' => $passes->where('overdue', true)->count(),
                'oldest_days'   => (int) $passes->max('working_days'),
                'last_reminded' => $lastReminded[$userId] ?? null,
                'released'      => $passes->every(fn ($p) => in_array($p['gatepass_id'], $ids)),
                'passes'        => $passes->values()->all(),
            ];
        })->sortByDesc('oldest_days')->values();

        return [
            'employees' => $employees,
            'resolved'  => $all->filter(fn (array $p) => $p['model']->return_resolution && ! $this->isReturned($p['model']))
                ->map(fn (array $p) => $this->shape($p) + [
                    'name'       => $p['user']->name,
                    'resolution' => $p['model']->return_resolution,
                    'reason'     => $p['model']->return_resolution_reason,
                ])->values(),
            'stats' => [
                'passes'      => $outstanding->count(),
                'employees'   => $employees->count(),
                'over_seven'  => $outstanding->where('working_days', '>', 7)->count(),
                'return_rate' => $total ? round($returned / $total * 100, 1) : null,
            ],
        ];
    }

    /** Ids of users matching the category/division/name filters, or null when no such filter is set. */
    private function filteredUsers(array $filters): ?Collection
    {
        $category = $filters['category'] ?? null;
        $division = $filters['division_id'] ?? null;
        $search = trim((string) ($filters['search'] ?? ''));
        $map = self::CATEGORIES[$category] ?? null;

        if (! $map && ! $division && $search === '') {
            return null;
        }

        return User::query()
            ->when($map, fn ($q) => $q->whereIn('emp_category', $map))
            ->when($division, fn ($q) => $q->where('division_id', $division))
            ->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%"))
            ->pluck('id');
    }

    /**
     * Every finally approved pass dated within the range and before $asOf, with its owner.
     * gatepass_date is a string column, so dates are parsed here and unreadable ones skipped.
     */
    private function passes(string $from, string $to, ?array $userIds, Carbon $asOf): Collection
    {
        $users = User::query()
            ->whereNotNull('badge_id')->where('badge_id', '<>', '')
            ->when($userIds !== null, fn ($q) => $q->whereIn('id', $userIds))
            ->get(['id', 'name', 'badge_id', 'emp_category'])
            ->keyBy(fn (User $u) => (string) $u->badge_id);

        if ($users->isEmpty()) {
            return collect();
        }

        return GatePass::query()
            ->whereIn('status', GatePass::FINAL_STATUSES)
            ->when($userIds !== null, fn ($q) => $q->whereIn('badgeNumber', $users->keys()->filter(fn ($b) => ctype_digit((string) $b))->values()))
            ->get()
            ->map(function (GatePass $pass) use ($users, $from, $to, $asOf) {
                $user = $users->get((string) $pass->badgeNumber);
                try {
                    $date = trim((string) $pass->gatepass_date) === '' ? null : Carbon::parse($pass->gatepass_date)->toDateString();
                } catch (\Throwable) {
                    $date = null;
                }

                return $user && $date && $date >= $from && $date <= $to && $date < $asOf->toDateString()
                    ? ['model' => $pass, 'user' => $user, 'date' => $date]
                    : null;
            })
            ->filter()
            ->values();
    }

    private function shape(array $p): array
    {
        $pass = $p['model'];

        return [
            'gatepass_id' => $pass->id,
            'user_id'     => $p['user']->id,
            'controlno'   => $pass->controlno,
            'date'        => $p['date'],
            'type'        => $pass->gatepass_type,
            'destination' => $pass->destination,
            'applied_out' => $pass->gatepass_timeout,
            'applied_in'  => $pass->gatepass_timein,
        ];
    }

    /** Working days after the pass date up to and including $asOf: weekends and excusing holidays don't count. */
    private function workingDaysSince(string $date, Carbon $asOf, ?string $category): int
    {
        $start = Carbon::parse($date)->addDay();
        if ($start->gt($asOf)) {
            return 0;
        }

        $key = $category.'|'.$start->toDateString().'|'.$asOf->toDateString();
        $holidays = $this->holidays[$key] ??= (new HolidayCalendar())
            ->forRange($start->toDateString(), $asOf->toDateString(), $category);

        $count = 0;
        for ($day = $start; $day->lte($asOf); $day->addDay()) {
            if (! $day->isWeekend() && ! $holidays->get($day->toDateString())?->excusesWork()) {
                $count++;
            }
        }

        return $count;
    }
}
