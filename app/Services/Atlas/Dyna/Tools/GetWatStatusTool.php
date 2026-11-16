<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Weekly Assessment Tracker reviews by week and section: status, cycle and coordinator. Scoped by role. */
class GetWatStatusTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_wat_status'; }

    public function description(): string
    {
        return 'Weekly Assessment Tracker review status by week and section: status (for example draft, submitted, approved, returned), review '
             . 'cycle and the homeroom coordinator. The whole campus for the Administrator, OCD and class-records administrators; a division for '
             . 'a Division Chief or CID Chief (their coordinators); otherwise the coordinator\'s own reviews. Filter by status, a date in the week, or a section.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'status' => ['type' => 'string'],
            'week' => ['type' => 'string', 'description' => 'Any date in the week, YYYY-MM-DD.'],
            'section' => ['type' => 'string'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $scopes = app(DynaScope::class);
        $level = $scopes->level($user, 'class-records.admin');

        $query = DB::table('wat_reviews as w')->leftJoin('sections as s', 's.id', '=', 'w.section_id');
        $query = match ($level) {
            DynaScope::ALL => $query,
            DynaScope::DIVISION => $query->whereIn('w.coordinator_user_id', User::whereIn('division_id', $scopes->divisionIds($user) ?: [0])->select('id')),
            default => $query->where('w.coordinator_user_id', $user->id),
        };
        $showingFor = $level === DynaScope::OWN ? 'your own reviews' : $scopes->label($user, 'class-records.admin');

        if (! empty($input['week'])) {
            try {
                $query->where('w.week_start', Carbon::parse((string) $input['week'])->startOfWeek(Carbon::MONDAY)->toDateString());
            } catch (\Throwable) {
                return ['error' => 'I could not read that date. Use YYYY-MM-DD.'];
            }
        }
        if (! empty($input['section'])) {
            $query->where('s.sectionname', 'like', '%'.addcslashes((string) $input['section'], '%_\\').'%');
        }

        $counts = (clone $query)->selectRaw('w.status, count(*) c')->groupBy('w.status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all();
        if (! empty($input['status'])) {
            $query->where('w.status', (string) $input['status']);
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            return ['total' => 0, 'showing_for' => $showingFor, 'note' => "No Weekly Assessment Tracker reviews match for {$showingFor}."];
        }

        $page = (clone $query)->orderByDesc('w.week_start')->orderBy('s.levelid')->orderBy('s.sectionname')->limit(self::LIMIT)
            ->get(['w.week_start', 'w.status', 'w.cycle', 'w.coordinator_user_id', 's.levelid', 's.sectionname']);
        $names = User::whereIn('id', $page->pluck('coordinator_user_id')->filter())->pluck('name', 'id');
        $rows = $page->map(fn ($r) => [
            'week' => Carbon::parse($r->week_start)->format('Y-m-d'), 'section' => $r->levelid ? "G{$r->levelid} {$r->sectionname}" : (string) $r->sectionname,
            'status' => str_replace('_', ' ', (string) $r->status), 'cycle' => (int) $r->cycle, 'coordinator' => $names[$r->coordinator_user_id] ?? '—',
        ])->all();

        return [
            'showing_for' => $showingFor, 'total' => $total, 'count_by_status' => $counts, 'showing' => count($rows),
            'ui' => [$this->tableCard('Weekly Assessment Tracker reviews ('.$showingFor.')', [
                ['key' => 'week', 'label' => 'Week of', 'format' => 'date'], ['key' => 'section', 'label' => 'Section'], ['key' => 'status', 'label' => 'Status'],
                ['key' => 'cycle', 'label' => 'Cycle', 'align' => 'right'], ['key' => 'coordinator', 'label' => 'Coordinator'],
            ], $rows, null, $total > self::LIMIT ? 'Newest '.self::LIMIT.' of '.$total.'.' : 'Newest week first', 'wat-reviews')],
        ];
    }
}
