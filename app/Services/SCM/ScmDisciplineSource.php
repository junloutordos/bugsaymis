<?php

namespace App\Services\SCM;

use Illuminate\Support\Facades\DB;

class ScmDisciplineSource
{
    /**
     * @param  list<int>  $studentIds
     * @return array<int, list<array{case_no:string,offense:string,date:string,status:string,sanction:?string,resolution:?string,interventions:?string}>>
     */
    public function casesFor(array $studentIds, string $start, string $end): array
    {
        if ($studentIds === []) {
            return [];
        }

        $rows = DB::table('discipline_cases as dc')
            ->leftJoin('discipline_offenses as dof', 'dof.id', '=', 'dc.offense_id')
            ->whereIn('dc.student_id', $studentIds)
            ->whereNotIn('dc.status', ['cancelled', 'dismissed'])
            ->whereRaw('COALESCE(dc.incident_date, dc.date_filed) BETWEEN ? AND ?', [$start, $end])
            ->orderByRaw('COALESCE(dc.incident_date, dc.date_filed)')
            ->select('dc.student_id', 'dc.case_no', 'dc.nature_of_offense', 'dc.incident_date', 'dc.date_filed',
                'dc.status', 'dc.sanction', 'dc.resolution', 'dc.interventions_done', 'dof.title as offense_title')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->student_id][] = [
                'case_no' => (string) $r->case_no,
                'offense' => $r->offense_title ?: ($r->nature_of_offense ?: 'Unspecified'),
                'date' => substr((string) ($r->incident_date ?: $r->date_filed), 0, 10),
                'status' => (string) $r->status,
                'sanction' => $r->sanction,
                'resolution' => $r->resolution,
                'interventions' => $r->interventions_done,
            ];
        }

        return $out;
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<int, array{discipline:int, clinic:int}>
     */
    public function contextCounts(array $studentIds, string $start, string $end): array
    {
        $out = [];
        foreach ($studentIds as $id) {
            $out[(int) $id] = ['discipline' => 0, 'clinic' => 0];
        }
        if ($studentIds === []) {
            return $out;
        }

        $discipline = DB::table('discipline_cases')->whereIn('student_id', $studentIds)
            ->whereNotIn('status', ['cancelled', 'dismissed'])
            ->whereRaw('COALESCE(incident_date, date_filed) BETWEEN ? AND ?', [$start, $end])
            ->groupBy('student_id')->selectRaw('student_id, COUNT(*) as c')->pluck('c', 'student_id');
        $clinic = DB::table('consultations')->whereIn('student_id', $studentIds)
            ->whereRaw('DATE(COALESCE(date_attended, scheduled_at, created_at)) BETWEEN ? AND ?', [$start, $end])
            ->groupBy('student_id')->selectRaw('student_id, COUNT(*) as c')->pluck('c', 'student_id');

        foreach ($discipline as $sid => $c) {
            $out[(int) $sid]['discipline'] = (int) $c;
        }
        foreach ($clinic as $sid => $c) {
            $out[(int) $sid]['clinic'] = (int) $c;
        }

        return $out;
    }
}
