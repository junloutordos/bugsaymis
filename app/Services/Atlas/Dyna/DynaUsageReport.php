<?php

namespace App\Services\Atlas\Dyna;

use Illuminate\Support\Facades\DB;

/** Per-user question counts for the admin page (tokens/cost columns arrive with the Phase 1 usage ledger). */
class DynaUsageReport
{
    /**
     * @param  array<int,int>  $userIds
     * @return array<int, array{today:int, week:int}>
     */
    public function forUsers(array $userIds): array
    {
        $rows = DB::table('dyna_messages as m')
            ->join('dyna_conversations as c', 'c.id', '=', 'm.dyna_conversation_id')
            ->where('m.role', 'user')
            ->where('m.created_at', '>=', now()->subDays(7)->startOfDay())
            ->whereIn('c.user_id', $userIds)
            ->groupBy('c.user_id')
            ->selectRaw('c.user_id, SUM(m.created_at >= ?) as today, COUNT(*) as week', [now()->startOfDay()])
            ->get()
            ->keyBy('user_id');

        $out = [];
        foreach ($userIds as $id) {
            $r = $rows->get($id);
            $out[$id] = ['today' => (int) ($r->today ?? 0), 'week' => (int) ($r->week ?? 0)];
        }

        return $out;
    }
}
