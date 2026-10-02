<?php

namespace App\Services\SCM;

use Illuminate\Support\Facades\DB;

/**
 * Guidance referral METADATA ONLY. concern/description/intervention/counselor_notes/difficulties_presented
 * are confidential and must never be selected here.
 */
class ScmGuidanceSource
{
    /** @param list<int> $studentIds */
    public function forStudents(array $studentIds, string $start, string $end): array
    {
        if ($studentIds === []) {
            return [];
        }

        $when = 'COALESCE(gc.date_time_assigned, gc.date_time_preferred, gc.created_at)';

        $rows = DB::table('guidance_consultations as gc')
            ->leftJoin('guidance_session_reports as gsr', 'gsr.consultation_id', '=', 'gc.id')
            ->whereIn('gc.requestor_id', $studentIds)
            ->whereIn('gc.consultation_type', ['student', 'referred'])
            ->whereRaw("DATE({$when}) BETWEEN ? AND ?", [$start, $end])
            ->groupBy('gc.id')
            ->orderByRaw($when)
            ->selectRaw("gc.id, gc.requestor_id, gc.consultation_type, gc.referral_category, gc.status, DATE({$when}) as occurred_on, COUNT(gsr.id) as session_reports")
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->requestor_id][] = [
                'id' => (int) $r->id,
                'date' => (string) $r->occurred_on,
                'type' => (string) $r->consultation_type,
                'categories' => $r->referral_category,
                'status' => (string) $r->status,
                'session_report' => (int) $r->session_reports > 0,
            ];
        }

        return $out;
    }
}
