<?php

namespace App\Services\SCM;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmPacket;

/**
 * "Summary Report for the Scholarship Committee Meeting": one row per grade level, folded up from the advisers'
 * SCM packets of one school year and quarter. Submitted/checked/locked packets are read from their frozen snapshots
 * (so the report matches what the advisers signed); drafts are counted from live data unless `$finalOnly` is set, so the
 * report can be shown while still tentative. It is `tentative` until every section has a frozen packet.
 * Sections without a counted packet are listed in `coverage` and contribute nothing to the numbers.
 */
class ScmSummaryReportService
{
    public const LEVELS = [7, 8, 9, 10, 11, 12];

    private const ORDINALS = [1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth'];

    private const FROZEN = ['submitted', 'checked', 'locked'];

    public function __construct(
        private ScmPacketService $packets,
        private ScmSignatoryResolver $signatories,
    ) {
    }

    public function build(SchoolYear $sy, int $quarter, bool $finalOnly = false): array
    {
        $includeDrafts = ! $finalOnly;
        $sections = Section::where('school_year_id', $sy->id)->where('is_active', true)
            ->whereIn('levelid', self::LEVELS)->homeroom()
            ->orderBy('levelid')->orderBy('sectionname')->get();
        $packets = ScmPacket::where('school_year_id', $sy->id)->where('quarter', $quarter)
            ->whereIn('section_id', $sections->pluck('id'))->get()->keyBy('section_id');

        $levels = [];
        foreach (self::LEVELS as $level) {
            $levels[$level] = $this->emptyRow() + ['level' => $level, 'sections' => 0, 'sections_counted' => 0, 'sections_final' => 0, 'sections_draft' => 0]
                + ['male' => $this->emptyRow(), 'female' => $this->emptyRow()];
        }
        $coverage = [];

        foreach ($sections as $section) {
            $level = (int) $section->levelid;
            $packet = $packets->get($section->id);
            $counted = $packet && (in_array($packet->status, self::FROZEN, true) || ($includeDrafts && $packet->status === 'draft'));
            $levels[$level]['sections']++;
            $coverage[] = [
                'level' => $level, 'section' => (string) $section->sectionname,
                'status' => $packet?->status, 'counted' => (bool) $counted,
            ];
            if (! $counted) {
                continue;
            }

            foreach ($this->metrics($this->packets->viewModel($packet)) as $key => $bucket) {
                $this->fold($levels[$level][$key], $bucket);
                $this->fold($levels[$level], $bucket);
            }
            $levels[$level]['sections_counted']++;
            $levels[$level][$packet->status === 'draft' ? 'sections_draft' : 'sections_final']++;
        }

        $rows = array_values(array_map(fn (array $r) => $this->present($r), $levels));
        $total = $this->emptyRow() + ['sections' => 0, 'sections_counted' => 0, 'sections_final' => 0, 'sections_draft' => 0]
            + ['male' => $this->emptyRow(), 'female' => $this->emptyRow()];
        foreach ($levels as $r) {
            $this->fold($total, $r);
            $this->fold($total['male'], $r['male']);
            $this->fold($total['female'], $r['female']);
            $total['sections'] += $r['sections'];
            $total['sections_counted'] += $r['sections_counted'];
            $total['sections_final'] += $r['sections_final'];
            $total['sections_draft'] += $r['sections_draft'];
        }

        return [
            'school_year' => ['id' => $sy->id, 'name' => $sy->name],
            'quarter' => $quarter,
            'ordinal' => self::ORDINALS[$quarter] ?? (string) $quarter,
            'final_only' => $finalOnly,
            'tentative' => $total['sections'] === 0 || $total['sections_final'] !== $total['sections'],
            'rows' => $rows,
            'total' => $this->present($total + ['level' => null]),
            'coverage' => $coverage,
            'complete' => $total['sections'] > 0 && $total['sections'] === $total['sections_counted'],
            'signatories' => $this->signatureBlocks($sy->id),
        ];
    }

    /** @return array{students:int,directors_list:int,good_standing:int,substandard_gwa:int,substandard_smct:int,low_grade:int,best:?float,worst:?float,problems:int} */
    private function emptyRow(): array
    {
        return ['students' => 0, 'directors_list' => 0, 'good_standing' => 0, 'substandard_gwa' => 0, 'substandard_smct' => 0,
            'low_grade' => 0, 'best' => null, 'worst' => null, 'problems' => 0];
    }

    /**
     * Numbers of one packet view model (frozen snapshot or live), split by sex.
     *
     * @return array{male:array,female:array}
     */
    private function metrics(array $vm): array
    {
        $docs = $vm['documents'];
        $standard = (float) ($vm['meta']['rules']['standard_gwa'] ?? 2.25);
        // The packet files each student under `males` / `females` (the collector normalises sex to M/F; non-M is F).
        $buckets = ['male' => ['key' => 'males', 'sex' => 'M'], 'female' => ['key' => 'females', 'sex' => 'F']];

        $out = [];
        foreach ($buckets as $name => ['key' => $listKey, 'sex' => $sex]) {
            $m = $this->emptyRow();
            $m['students'] = count(array_filter($vm['roster'] ?? [], fn ($s) => (($s['sex'] ?? 'F') === 'M' ? 'M' : 'F') === $sex));
            $m['directors_list'] = (int) ($docs['directors_list']['count'][$name] ?? 0);
            $m['low_grade'] = (int) ($docs['low_grade_summary']['count'][$name] ?? 0);
            $m['problems'] = count(array_filter($docs['academic_behavior_summary']['rows'] ?? [], fn ($r) => (($r['sex'] ?? 'F') === 'M' ? 'M' : 'F') === $sex));

            foreach ($docs['unexcused_summary'][$listKey] ?? [] as $r) {
                if (($r['remark'] ?? null) === 'Good Standing') {
                    $m['good_standing']++;
                }
            }
            foreach ($docs['grading_sheet'][$listKey] ?? [] as $r) {
                $gwa = $r['gwa'] ?? null;
                if ($gwa !== null) {
                    $gwa = (float) $gwa;
                    $m['substandard_gwa'] += $gwa > $standard ? 1 : 0;
                    $m['best'] = $m['best'] === null ? $gwa : min($m['best'], $gwa);
                    $m['worst'] = $m['worst'] === null ? $gwa : max($m['worst'], $gwa);
                }
                if (($r['smct'] ?? null) !== null && (float) $r['smct'] > $standard) {
                    $m['substandard_smct']++;
                }
            }
            $out[$name] = $m;
        }

        return $out;
    }

    private function fold(array &$into, array $from): void
    {
        foreach (['students', 'directors_list', 'good_standing', 'substandard_gwa', 'substandard_smct', 'low_grade', 'problems'] as $k) {
            $into[$k] += $from[$k];
        }
        foreach (['best' => 'min', 'worst' => 'max'] as $k => $fn) {
            if ($from[$k] !== null) {
                $into[$k] = $into[$k] === null ? $from[$k] : $fn($into[$k], $from[$k]);
            }
        }
    }

    /** Best/worst GWA are shown truncated (never rounded) to 2 decimals, like every SCM grade. */
    private function present(array $r): array
    {
        $r['best'] = $r['best'] === null ? null : ScmDocumentTables::truncGrade($r['best']);
        $r['worst'] = $r['worst'] === null ? null : ScmDocumentTables::truncGrade($r['worst']);
        foreach (['male', 'female'] as $k) {
            if (isset($r[$k])) {
                $r[$k] = $this->present($r[$k]);
            }
        }

        return $r;
    }

    /** @return array{prepared:list<array>,verified:list<array>,noted:list<array>} */
    private function signatureBlocks(int $schoolYearId): array
    {
        $by = collect($this->signatories->resolve(0, $schoolYearId))->keyBy('role_key');
        $pick = fn (array $keys) => array_values(array_filter(array_map(
            fn ($k) => isset($by[$k]) ? ['name' => $by[$k]['name'], 'title' => $by[$k]['title']] : null, $keys,
        )));

        return [
            'prepared' => $pick(['acid_aa', 'acid_sa']),
            'verified' => $pick(['cid_chief']),
            'noted' => $pick(['campus_director']),
        ];
    }
}
