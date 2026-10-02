<?php

namespace App\Services\SCM;

class ScmCompleteness
{
    /** @return array{narratives:int,ratings:int,items:list<string>} */
    public static function for(array $vm): array
    {
        $items = [];
        $narratives = 0;
        $docs = $vm['documents'];

        foreach ($docs['low_grade_report']['entries'] ?? [] as $e) {
            if ($e['needs_narrative']) {
                $narratives++;
                $items[] = "Low grade report — {$e['name']} ({$e['subject_key']})";
            }
        }
        foreach ($docs['smct_gwa_summary']['rows'] ?? [] as $r) {
            if ($r['needs_narrative']) {
                $narratives++;
                $items[] = "SMCT / GWA summary — {$r['name']}";
            }
        }
        foreach ($docs['anecdotal_report']['rows'] ?? [] as $r) {
            if ($r['needs_narrative']) {
                $narratives++;
                $items[] = "Anecdotal report — {$r['name']}";
            }
        }

        $ratings = 0;
        foreach (array_merge($docs['character_rating']['males'] ?? [], $docs['character_rating']['females'] ?? []) as $r) {
            if (! $r['complete']) {
                $ratings++;
                $items[] = "Character rating — {$r['name']}";
            }
        }

        return ['narratives' => $narratives, 'ratings' => $ratings, 'items' => $items];
    }
}
