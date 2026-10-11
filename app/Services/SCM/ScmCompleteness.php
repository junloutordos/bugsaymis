<?php

namespace App\Services\SCM;

class ScmCompleteness
{
    /** @return array{narratives:int,ratings:int,grades:int,items:list<string>} */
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
                $min = (int) ($docs['character_rating']['min_raters'] ?? 5);
                $items[] = ($r['source'] ?? 'manual') === 'teachers'
                    ? "Character rating — {$r['name']} ({$r['raters']} of {$min} teachers)"
                    : "Character rating — {$r['name']}";
            }
        }
        // Which subject teachers have not marked their Character Rating complete yet — only worth
        // listing while some scholar's rating is still incomplete (a fully filled packet needs no chasing).
        if ($ratings > 0) {
            foreach ($docs['character_rating']['board'] ?? [] as $b) {
                if ($b['status'] !== 'complete') {
                    $items[] = "Character rating not submitted — {$b['subject']} ({$b['rater']})";
                }
            }
        }

        // A student whose GWA is null has no usable grades yet (missing class record or nothing encoded).
        $grades = 0;
        foreach (array_merge($docs['grading_sheet']['males'] ?? [], $docs['grading_sheet']['females'] ?? []) as $r) {
            if ($r['gwa'] === null) {
                $grades++;
                $items[] = "Grades — {$r['name']}";
            }
        }

        return ['narratives' => $narratives, 'ratings' => $ratings, 'grades' => $grades, 'items' => $items];
    }
}
