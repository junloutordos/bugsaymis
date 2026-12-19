<?php

namespace App\Services\IHeat;

use App\Models\Division;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use Mpdf\Mpdf;

/** Data and PDF rendering for the iHEAT reports. Totals count approved assessments only. */
class ReportService
{
    private const NAMES = [1 => 'Minimal', 2 => 'Low', 3 => 'Moderate', 4 => 'High', 5 => 'Very High'];

    /** Consolidated roster of a cycle, grouped by division. Drafts are left out; unapproved rows are listed but never counted. */
    public function roster(Cycle $cycle): array
    {
        $assessments = Assessment::query()->with('user')
            ->where('cycle_id', $cycle->id)->where('status', '<>', Assessment::DRAFT)->get();
        $divisions = Division::whereIn('id', $assessments->pluck('user.division_id')->filter()->unique())->pluck('division_name', 'id');

        $rows = $assessments->map(function (Assessment $a) use ($divisions) {
            $final  = $a->status === Assessment::APPROVED;
            $scores = $a->final_scores ?? $a->declared_scores ?? [];

            return [
                'id' => $a->id, 'division' => $divisions[$a->user->division_id] ?? 'No division assigned',
                'name' => $a->user->name, 'position' => $a->user->position, 'workstation' => $a->workstation, 'revision' => $a->revision,
                'a' => $scores['a'] ?? null, 'b' => $scores['b'] ?? null, 'c' => $scores['c'] ?? null, 'd' => $scores['d'] ?? null, 'e' => $scores['e'] ?? null,
                'index' => $a->final_index ?? $a->declared_index,
                'category' => $final ? $a->category : null,
                'status' => $a->status,
            ];
        });

        $groups = $rows->groupBy('division')->sortKeys()->map(function ($list, $name) {
            $list = $list->sortBy('name')->values();
            $approved = $list->where('status', Assessment::APPROVED);

            return [
                'name' => $name, 'rows' => $list->all(),
                'approved' => $approved->count(), 'high' => $approved->where('category', 'High Risk')->count(),
                'low' => $approved->where('category', 'Low Risk')->count(), 'pending' => $list->count() - $approved->count(),
            ];
        })->values();

        return [
            'cycle'     => ['id' => $cycle->id, 'name' => $cycle->name],
            'divisions' => $groups->all(),
            'totals'    => [
                'approved' => $groups->sum('approved'), 'high' => $groups->sum('high'),
                'low' => $groups->sum('low'), 'pending' => $groups->sum('pending'),
            ],
        ];
    }

    /** Everything the per-employee report prints. Signatories are the ones frozen when it was approved. */
    public function assessment(Assessment $a): array
    {
        $a->loadMissing('user', 'cycle');
        $r = $a->rubric_snapshot;
        $answers = $a->answers ?? [];
        $adjust  = (array) ($a->adjustments ?? []);
        $effective = fn (string $k) => $adjust[$k]['value'] ?? ($answers[$k] ?? null);
        $pick = fn (array $list, $score) => collect($list)->firstWhere('score', $score);
        $text = fn ($o) => $o ? $o['label'].'. '.$o['description'] : '—';

        $b = (array) $effective('b');
        $checked = collect($r['e'])->flatMap(fn ($g) => $g['items'])->filter(fn ($i) => in_array($i['key'], (array) $effective('e'), true))->pluck('label');
        $texts = [
            'a' => $text($pick($r['a'], $effective('a'))),
            'b' => collect($r['b'])->map(fn ($t) => $t['label'].': '.(isset($b[$t['key']]) ? $b[$t['key']].' · '.self::NAMES[$b[$t['key']]] : '—'))->implode('; '),
            'c' => $text($pick($r['c'], $effective('c'))),
            'd' => $text($pick($r['d'], $effective('d'))),
            'e' => $checked->isEmpty() ? 'No special conditions checked.' : $checked->implode(' · '),
        ];
        $titles = ['a' => 'A. Nature of work', 'b' => 'B. Workplace hazard level', 'c' => 'C. Severity of potential harm', 'd' => 'D. Residual risk (safety controls)', 'e' => 'E. Other hazard conditions'];
        $final  = $a->final_scores ?? $a->declared_scores;

        return [
            'reference' => $a->reference(), 'cycle' => $a->cycle->name,
            'employee'  => [
                'name' => $a->user->name, 'position' => $a->user->position, 'category' => $a->user->emp_category,
                'office' => $a->user->officeName(), 'division' => $a->user->division_id ? Division::whereKey($a->user->division_id)->value('division_name') : null,
            ],
            'workstation' => $a->workstation,
            'weights'     => $r['weights'],
            'components'  => collect(['a', 'b', 'c', 'd', 'e'])->map(fn ($k) => [
                'key' => $k, 'title' => $titles[$k], 'weight' => $r['weights'][$k], 'declared' => $a->declared_scores[$k], 'final' => $final[$k],
                'text' => $texts[$k], 'adjusted' => isset($adjust[$k]), 'reason' => $adjust[$k]['reason'] ?? null,
            ])->all(),
            'declared_index' => $a->declared_index, 'final_index' => $a->final_index ?? $a->declared_index, 'category' => $a->category,
            'signatories' => (array) $a->signatories,
            'decided_at'  => $a->decided_at,
            'submitted_at' => $a->submitted_at,
            'is_final'    => $a->status === Assessment::APPROVED,
            'status_label' => ['submitted' => 'waiting for the committee', 'under_review' => 'under committee review', 'returned' => 'returned to the employee for corrections', 'declined' => 'declined by the committee', 'draft' => 'draft'][$a->status] ?? $a->status,
        ];
    }

    /** Renders a view to PDF bytes inside the campus letterhead: the portrait banner, or the landscape one (full page width) for landscape pages. */
    public function pdf(string $view, array $data, string $title, bool $landscape = false, ?string $watermark = null): string
    {
        $headerPath = public_path($landscape ? 'images/report_header_landscape.jpg' : 'images/report_header.jpeg');
        $footerPath = public_path($landscape ? 'images/report_footer_landscape.jpg' : 'images/report_footer.jpeg');
        $pageWidthMm = $landscape ? 297 : 210;
        $bannerWidthMm = $landscape ? 297 : 186;
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * $bannerWidthMm) + 3 : 28;
        $footerMm = $fInfo ? round(($fInfo[1] / $fInfo[0]) * $bannerWidthMm) + 3 : 28;
        $side = $landscape ? 0 : 12; // landscape banners run edge to edge, so the content gets its own side padding below

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => $landscape ? 'A4-L' : 'A4',
            'margin_left' => $side, 'margin_right' => $side, 'margin_top' => $headerMm, 'margin_bottom' => $footerMm + 5,
            'margin_header' => 0, 'margin_footer' => 0, 'tempDir' => sys_get_temp_dir(),
        ]);
        $banner = fn (string $path) => '<div style="text-align:center;"><img src="'.$path.'" style="width:'.$bannerWidthMm.'mm;"></div>';
        $pageNo = '<div style="text-align:right;font-family:Arial,sans-serif;font-size:7pt;color:#64748b;padding:0 '.($landscape ? 12 : 0).'mm;">Page {PAGENO} of {nbpg}</div>';
        $mpdf->SetHTMLHeader($banner($headerPath));
        $mpdf->SetHTMLFooter($pageNo.$banner($footerPath));
        $mpdf->SetTitle($title);
        if ($watermark) {
            $mpdf->SetWatermarkText($watermark, 0.07);
            $mpdf->showWatermarkText = true;
        }
        $html = view($view, $data)->render();
        $mpdf->WriteHTML($landscape ? str_replace('<body>', '<body><div style="padding:0 12mm;">', str_replace('</body>', '</div></body>', $html)) : $html);

        return $mpdf->Output('', 'S');
    }
}
