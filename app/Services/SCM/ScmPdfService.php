<?php

namespace App\Services\SCM;

use Mpdf\Mpdf;

class ScmPdfService
{
    private const STANDARD_CHECKED = [
        ['homeroom_coordinator', 'registrar'], ['acid_aa', 'acid_sa'], ['ssd_chief', 'cid_chief'], ['campus_director'],
    ];

    /** Per-document override of the "Checked by" rows (role keys), following each template sheet. */
    private const CHECKED = [
        'low_grade_report' => [['homeroom_coordinator', 'acid_sa'], ['acid_aa', 'ssd_chief'], ['cid_chief', 'campus_director']],
        'academic_behavior_summary' => [
            ['homeroom_coordinator', 'student_conduct_officer', 'sco_chair'], ['acid_sa', 'acid_aa'], ['ssd_chief', 'cid_chief', 'campus_director'],
        ],
    ];

    /** @return string PDF bytes */
    public function render(array $vm, ?string $docKey = null): string
    {
        $available = array_values(array_filter(ScmDocuments::ORDER, fn ($k) => isset($vm['documents'][$k])));
        $keys = $docKey === null ? $available : [$docKey];
        abort_if($keys === [] || ($docKey !== null && ! in_array($docKey, $available, true)), 404, 'Unknown document.');

        $signatures = [];
        foreach ($keys as $k) {
            $signatures[$k] = $this->signatureBlocks($vm, $k);
        }

        $letterhead = [
            'P' => $this->letterhead('report_header.jpeg', 'report_footer.jpeg', 210),
            'L' => $this->letterhead('report_header_landscape.jpg', 'report_footer_landscape.jpg', 297),
        ];
        $first = in_array($keys[0], ScmDocuments::LANDSCAPE, true) ? 'L' : 'P';

        $html = view('scm.packet', [
            'vm' => $vm, 'keys' => $keys, 'tables' => ScmDocumentTables::forViewModel($vm), 'signatures' => $signatures,
            'letterhead' => $letterhead, 'withAdjustments' => $docKey === null,
        ])->render();

        // Full-bleed letterhead pages: margins are 0 and each document pads its own content.
        // Orientation, margins and header/footer switch per document through <pagebreak> in the view.
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $first === 'L' ? 'A4-L' : 'A4',
            'margin_left' => 0, 'margin_right' => 0,
            'margin_top' => $letterhead[$first]['top'], 'margin_bottom' => $letterhead[$first]['bottom'],
            'margin_header' => 0, 'margin_footer' => 0,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetHTMLHeader('<img src="'.$letterhead[$first]['header'].'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter(view('scm._footer', ['lh' => $letterhead[$first]])->render());
        $mpdf->SetTitle('SCM Documents — Grade '.$vm['meta']['level'].' '.$vm['meta']['section'].' — '.$vm['meta']['quarter_label']);
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /** The campus-wide Summary Report for the Scholarship Committee Meeting (landscape, letterhead like the packets). @return string PDF bytes */
    public function renderSummary(array $report): string
    {
        $lh = $this->letterhead('report_header_landscape.jpg', 'report_footer_landscape.jpg', 297);
        $html = view('scm.summary-report', ['r' => $report])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4-L',
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => $lh['top'], 'margin_bottom' => $lh['bottom'],
            'margin_header' => 0, 'margin_footer' => 0, 'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetHTMLHeader('<img src="'.$lh['header'].'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter(view('scm._footer', ['lh' => $lh])->render());
        $mpdf->SetTitle('SCM Summary Report — '.$report['ordinal'].' Quarter, S.Y. '.$report['school_year']['name'].($report['tentative'] ? ' (TENTATIVE)' : ''));
        if ($report['tentative']) {
            $mpdf->SetWatermarkText('TENTATIVE', 0.07);
            $mpdf->showWatermarkText = true;
        }
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /** @return array{prepared:array{name:string,title:string},checked:list<list<array{name:string,title:string}>>} */
    private function signatureBlocks(array $vm, string $key): array
    {
        $by = collect($vm['signatories'] ?? [])->keyBy('role_key');
        $person = fn (string $role) => isset($by[$role]) ? ['name' => $by[$role]['name'], 'title' => $by[$role]['title']] : null;

        $checked = [];
        foreach (self::CHECKED[$key] ?? self::STANDARD_CHECKED as $row) {
            $people = array_values(array_filter(array_map($person, $row)));
            $people !== [] && $checked[] = $people;
        }

        return ['prepared' => ['name' => (string) ($vm['meta']['adviser'] ?? ''), 'title' => 'Homeroom Adviser'], 'checked' => $checked];
    }

    /** @return array{header:string,footer:string,top:float,bottom:float} margins sized from the images' aspect ratio */
    private function letterhead(string $header, string $footer, int $pageWidthMm): array
    {
        $headerPath = public_path('images/'.$header);
        $footerPath = public_path('images/'.$footer);
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);

        return [
            'header' => $headerPath,
            'footer' => $footerPath,
            'top' => $hInfo ? round(($hInfo[1] / $hInfo[0]) * $pageWidthMm) + 4 : 36,
            // Room for the page-number line above the footer image.
            'bottom' => ($fInfo ? round(($fInfo[1] / $fInfo[0]) * $pageWidthMm) : 33) + 8,
        ];
    }
}
