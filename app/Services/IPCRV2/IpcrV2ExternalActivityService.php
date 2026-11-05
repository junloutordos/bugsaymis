<?php

namespace App\Services\IPCRV2;

use App\Models\IPCRV2\IpcrV2Record;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Work that already lives in other modules and counts as activity on an IPCR V2 target, without anyone re-typing it
 * into the diary and without writing anything:
 *   - Submission Rating entries the employee tagged to the target;
 *   - committee-board accomplishment posts the employee made in the committee behind a committee-sourced support item.
 * Read-only. The My Accomplishments diary stays the employee's own; this only lets monitoring see the rest.
 */
class IpcrV2ExternalActivityService
{
    /**
     * Activity per record and per item for many records at once (a handful of grouped queries).
     *
     * @param  Collection<int, IpcrV2Record>  $records  with period loaded
     * @return array<int, array{items: array<string, array{submissions: int, posts: int}>, submissions: int, posts: int, last: ?string}>
     */
    public function batch(Collection $records): array
    {
        $ids = $records->pluck('id');
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['items' => [], 'submissions' => 0, 'posts' => 0, 'last' => null];
        }

        $touch = function (int $rid, string $key, string $field, int $n, ?string $last) use (&$out) {
            $cur = &$out[$rid];
            $cur['items'][$key] ??= ['submissions' => 0, 'posts' => 0];
            $cur['items'][$key][$field] += $n;
            $cur[$field] += $n;
            if ($last) {
                $d = Carbon::parse($last)->toDateString();
                $cur['last'] = $cur['last'] === null || $d > $cur['last'] ? $d : $cur['last'];
            }
        };

        // Submission Rating entries tagged to a target of the record.
        DB::table('submission_rating_ipcr_tags as t')
            ->join('submission_rating_entries as e', 'e.id', '=', 't.entry_id')
            ->whereIn('t.ipcr_v2_id', $ids)
            ->groupBy('t.ipcr_v2_id', 't.item_type', 't.item_id')
            ->selectRaw('t.ipcr_v2_id rid, t.item_type, t.item_id, COUNT(*) n, MAX(e.submitted_at) last')
            ->get()
            ->each(fn ($r) => $touch((int) $r->rid, $r->item_type . ':' . $r->item_id, 'submissions', (int) $r->n, $r->last));

        // Committee-board accomplishment posts for committee-sourced support items, inside each record's period.
        $recordById = $records->keyBy('id');
        DB::table('ipcr_v2_support_items as si')
            ->join('employee_functions as ef', 'ef.id', '=', 'si.employee_function_id')
            ->join('faculty_committee_assignments as fca', DB::raw("fca.id"), '=', DB::raw("CAST(SUBSTRING_INDEX(ef.sync_source_key, ':', -1) AS UNSIGNED)"))
            ->join('committee_tasks as ct', 'ct.committee_id', '=', 'fca.committee_id')
            ->join('committee_task_updates as u', function ($j) {
                $j->on('u.committee_task_id', '=', 'ct.id')->on('u.user_id', '=', 'fca.user_id')->where('u.is_accomplishment', '=', 1);
            })
            ->whereIn('si.ipcr_v2_id', $ids)
            ->where('ef.sync_source_key', 'like', 'committee_assignment:%')
            ->get(['si.id as item_id', 'si.ipcr_v2_id as rid', 'u.created_at as posted_at'])
            ->each(function ($r) use ($recordById, $touch) {
                $period = $recordById[$r->rid]->period ?? null;
                $at = Carbon::parse($r->posted_at);
                if (($period?->start_date && $at->lt($period->start_date->copy()->startOfDay())) || ($period?->end_date && $at->gt($period->end_date->copy()->endOfDay()))) {
                    return;
                }
                $touch((int) $r->rid, 'support:' . $r->item_id, 'posts', 1, $r->posted_at);
            });

        return $out;
    }

    /**
     * Per-target detail for the trail page: submissions (with average Q/E/T) and, for committee-sourced support items,
     * the committee's task progress for this employee.
     *
     * @return array<string, array{submissions: ?array, committee: ?array}> keyed "core:ID" / "support:ID"
     */
    public function detailFor(IpcrV2Record $record): array
    {
        $record->loadMissing('period', 'supportItems.employeeFunction');
        $out = [];

        DB::table('submission_rating_ipcr_tags as t')
            ->join('submission_rating_entries as e', 'e.id', '=', 't.entry_id')
            ->where('t.ipcr_v2_id', $record->id)
            ->groupBy('t.item_type', 't.item_id')
            ->selectRaw('t.item_type, t.item_id, COUNT(*) n, MAX(e.submitted_at) last, AVG(e.quality) q, AVG(e.efficiency) ef, AVG(e.timeliness) tm')
            ->get()
            ->each(function ($r) use (&$out) {
                $out[$r->item_type . ':' . $r->item_id]['submissions'] = [
                    'count' => (int) $r->n,
                    'last'  => $r->last ? Carbon::parse($r->last)->toDateString() : null,
                    'avg'   => ['quality' => $r->q !== null ? round($r->q, 2) : null, 'efficiency' => $r->ef !== null ? round($r->ef, 2) : null, 'timeliness' => $r->tm !== null ? round($r->tm, 2) : null],
                ];
            });

        $start = $record->period?->start_date?->copy()->startOfDay();
        $end   = $record->period?->end_date?->copy()->endOfDay();
        $today = Carbon::today();

        foreach ($record->supportItems as $item) {
            $key = $item->employeeFunction?->sync_source_key;
            if (! $key || ! str_starts_with($key, 'committee_assignment:')) {
                continue;
            }
            $assignment = DB::table('faculty_committee_assignments as a')
                ->leftJoin('committees as c', 'c.id', '=', 'a.committee_id')
                ->where('a.id', (int) substr($key, strlen('committee_assignment:')))
                ->first(['a.committee_id', 'a.user_id', 'a.role', DB::raw('COALESCE(c.name, a.committee_name) as committee_name')]);
            if (! $assignment) {
                continue;
            }

            $tasks = DB::table('committee_tasks as ct')
                ->join('committee_task_user as cu', 'cu.committee_task_id', '=', 'ct.id')
                ->where('ct.committee_id', $assignment->committee_id)->where('cu.user_id', $assignment->user_id)
                ->get(['ct.status', 'ct.due_date']);

            $posts = DB::table('committee_task_updates as u')
                ->join('committee_tasks as ct', 'ct.id', '=', 'u.committee_task_id')
                ->where('ct.committee_id', $assignment->committee_id)->where('u.user_id', $assignment->user_id)->where('u.is_accomplishment', 1)
                ->when($start, fn ($q) => $q->where('u.created_at', '>=', $start))
                ->when($end, fn ($q) => $q->where('u.created_at', '<=', $end))
                ->selectRaw('COUNT(*) n, MAX(u.created_at) last')->first();

            $out['support:' . $item->id]['committee'] = [
                'name'  => $assignment->committee_name,
                'role'  => $assignment->role,
                'tasks' => [
                    'total'   => $tasks->count(),
                    'done'    => $tasks->where('status', 'done')->count(),
                    'overdue' => $tasks->filter(fn ($t) => $t->status !== 'done' && $t->due_date && Carbon::parse($t->due_date)->lt($today))->count(),
                ],
                'posts' => ['count' => (int) ($posts->n ?? 0), 'last' => $posts?->last ? Carbon::parse($posts->last)->toDateString() : null],
            ];
        }

        return $out;
    }
}
