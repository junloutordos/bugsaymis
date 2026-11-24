<?php

namespace App\Services\SCM;

use App\Services\SCM\Documents\LowGradeSigners;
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
        // The Student Conduct Officer (by grade level) and the SCO Chairperson sign the consolidated rating too.
        'character_rating' => [
            ['homeroom_coordinator', 'student_conduct_officer', 'sco_chair'], ['acid_aa', 'acid_sa'], ['ssd_chief', 'cid_chief'], ['campus_director'],
        ],
    ];

    /**
     * @param  array<string,array{image:?string,signed_at:string,name:string}>  $signed  role → signature (ScmSigningService::printData)
     * @param  array{qr:string,url:string,count:int}|null  $footer  verification QR for the packet's signatures
     * @param  list<array{user_id:?int,name:string,subjects:list<string>}>  $teachers  ScmSigningService::teacherRoster — printed on the Summary of Grading Sheet
     * @return string PDF bytes
     */
    public function render(array $vm, ?string $docKey = null, array $signed = [], ?array $footer = null, array $teachers = []): string
    {
        // Entries of snapshots frozen before they carried the student's sex/dormer status are filled in (Life Coach / Dorm Manager).
        if (isset($vm['documents']['low_grade_report'])) {
            $vm['documents']['low_grade_report']['entries'] = LowGradeSigners::entries($vm);
        }
        $available = array_values(array_filter(ScmDocuments::ORDER, fn ($k) => isset($vm['documents'][$k])));
        $keys = $docKey === null ? $available : [$docKey];
        abort_if($keys === [] || ($docKey !== null && ! in_array($docKey, $available, true)), 404, 'Unknown document.');

        $signatures = [];
        foreach ($keys as $k) {
            $signatures[$k] = $this->signatureBlocks($vm, $k, $signed, $k === 'grading_sheet' ? $teachers : []);
        }

        // The verification QR sits under each document's signatories, and its caption counts THAT page's signatories only.
        $docFooters = [];
        foreach ($keys as $k) {
            $docFooters[$k] = $footer ? $this->pageFooter($footer, $this->pageSignatories($vm, $k, $signatures[$k]), $signed) : null;
        }

        $letterhead = [
            'P' => $this->letterhead('report_header.jpeg', 'report_footer.jpeg', 210),
            'L' => $this->letterhead('report_header_landscape.jpg', 'report_footer_landscape.jpg', 297),
        ];
        $first = in_array($keys[0], ScmDocuments::LANDSCAPE, true) ? 'L' : 'P';

        $html = view('scm.packet', [
            'vm' => $vm, 'keys' => $keys, 'tables' => ScmDocumentTables::forViewModel($vm, true), 'signatures' => $signatures,
            'letterhead' => $letterhead, 'withAdjustments' => $docKey === null, 'docFooters' => $docFooters, 'signed' => $signed,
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
        $this->writeSigned($mpdf, $html);

        return $mpdf->Output('', 'S');
    }

    /**
     * The CID Academic Performance Form (PSHS-00-F-CID-12), one Letter page per low-grade student and subject. The form
     * carries its own title block, so it has no letterhead. @return string PDF bytes
     */
    public function renderForms(array $vm, int|string|null $studentId = null, ?string $subjectKey = null, array $signed = [], ?array $footer = null): string
    {
        $forms = array_values(array_filter(
            $vm['documents'][ScmDocuments::FORM]['forms'] ?? [],
            fn ($f) => ($studentId === null || (int) $f['student_id'] === (int) $studentId) && ($subjectKey === null || $f['subject_key'] === $subjectKey),
        ));
        abort_if($forms === [], 404, 'No Academic Performance Form for this selection.');

        $by = collect($vm['signatories'] ?? [])->keyBy('role_key');
        $html = view('scm.forms.academic-performance', [
            'forms' => array_map(fn ($f) => $this->formView($f, $vm['meta']), $forms),
            'campus' => 'Caraga Region',
            'cidChief' => $signed['cid_chief']['name'] ?? $by['cid_chief']['name'] ?? '',
            'cidSig' => $signed['cid_chief'] ?? null,
            'sigFooter' => $footer ? $this->pageFooter($footer, ['cid_chief'], $signed) : null,
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'Letter',
            'margin_left' => 20, 'margin_right' => 20, 'margin_top' => 12, 'margin_bottom' => 14,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle('Academic Performance Form — Grade '.$vm['meta']['level'].' '.$vm['meta']['section'].' — '.$vm['meta']['quarter_label']);
        $mpdf->SetHTMLFooter('<div style="font-size:7.5pt; font-family:freeserif;">PSHS-00-F-CID-12-Ver02-Rev0-02/01/20</div>');
        $this->writeSigned($mpdf, $html);

        return $mpdf->Output('', 'S');
    }

    /**
     * Every drawn signature is inlined as a base64 data URI in each slot, so a fully signed packet passes mPDF's
     * default pcre.backtrack_limit (1 MB) in a single WriteHTML (ERR-2026-0212). Raised only for the call.
     */
    private function writeSigned(Mpdf $mpdf, string $html): void
    {
        $prev = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) (10 * 1000 * 1000));
        try {
            $mpdf->WriteHTML($html);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $prev);
        }
    }

    /** Pads the form's tables to the blank rows of the printed template and formats numbers (grades truncated, never rounded). */
    private function formView(array $f, array $meta): array
    {
        $g = fn ($v) => ScmDocumentTables::gradeText($v);
        $pct = fn ($v) => $v === null ? '' : number_format($v, 2, '.', '').'%';
        $rows = array_map(fn ($c) => ['label' => $c['label'], 'raw' => $c['raw'], 'percent' => $pct($c['percent'])], $f['components']);
        while (count($rows) < 5) {
            $rows[] = ['label' => '', 'raw' => '', 'percent' => ''];
        }
        $interventions = array_map(fn ($i) => [
            'date' => $i['date'] ? \Carbon\Carbon::parse($i['date'])->format('M j, Y') : '', 'intervention' => $i['intervention'], 'remarks' => $i['remarks'],
        ], $f['interventions']);
        while (count($interventions) < 6) {
            $interventions[] = ['date' => '', 'intervention' => '', 'remarks' => ''];
        }
        // Section C is ruled lines: wrap the text onto them and keep at least the template's eight.
        $lines = [];
        foreach (explode("
", (string) $f['anecdotal']) as $para) {
            foreach (explode("
", wordwrap($para, 105, "
", true)) as $l) {
                $lines[] = $l;
            }
        }
        while (count($lines) < 8) {
            $lines[] = '';
        }

        return [
            'name' => $f['name'], 'subject' => $f['subject'], 'section' => 'Grade '.$meta['level'].' - '.$meta['section'], 'quarter' => $meta['quarter_label'],
            'rows' => $rows, 'total' => $pct($f['total']),
            // The tentative average keeps a third decimal (truncated) so it can differ from the final 2-decimal grade.
            'tentative' => $f['tentative'] === null ? '' : number_format(floor(round($f['tentative'] * 1000, 6)) / 1000, 3, '.', ''),
            'previous' => $f['previous'] === null ? '—' : $g($f['previous']),
            'final' => $g($f['final']),
            'interventions' => $interventions, 'anecdotal' => $lines, 'teacher' => $f['teacher'] ?? '', 'unit_head' => $f['unit_head'] ?? '',
        ];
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

    /**
     * Role keys of everyone who signs a document page (each counted once, however many lines they appear on): the adviser,
     * the "Checked by" roles, the subject teachers of the Summary of Grading Sheet, and the adviser and teachers printed
     * inside the Report on Low Grade. Unlinked or unassigned lines still count — they are printed signature lines.
     *
     * @param  array{prepared:array,checked:list<list<array>>,teachers:list<array>}  $blocks  signatureBlocks() of the page
     * @return list<string>
     */
    public function pageSignatories(array $vm, string $key, array $blocks): array
    {
        $keys = [];
        if (! empty($blocks['prepared']['name'])) {
            $keys[] = 'adviser';
        }
        foreach ($blocks['checked'] as $row) {
            foreach (array_slice($row, 0, 3) as $p) {   // the template prints at most three to a row
                $keys[] = $p['role'];
            }
        }
        foreach ($blocks['teachers'] as $t) {
            $keys[] = $t['key'];
        }
        if ($key === 'low_grade_report') {
            foreach ($vm['documents'][$key]['entries'] ?? [] as $e) {
                $keys[] = 'adviser';
                foreach ($e['teachers'] ?? [] as $t) {
                    $keys[] = ScmSigningService::teacherKey((int) $t['id']);
                }
            }
            array_push($keys, ...LowGradeSigners::needed($vm));   // the Life Coach and the Dorm Manager(s) of dormer students
        }

        return array_values(array_unique($keys));
    }

    /** The packet footer with this page's own tally: `count` signed of `total` signatories on the page. */
    private function pageFooter(array $footer, array $roleKeys, array $signed): array
    {
        return [...$footer, 'count' => count(array_filter($roleKeys, fn ($r) => isset($signed[$r]))), 'total' => count($roleKeys)];
    }

    /**
     * "Prepared by" is the submitting adviser; each "Checked by" slot is the role's signer once signed (their own name and
     * signature), else the role's resolved name unsigned.
     *
     * @return array{prepared:array,checked:list<list<array>>}
     */
    private function signatureBlocks(array $vm, string $key, array $signed = [], array $teachers = []): array
    {
        $by = collect($vm['signatories'] ?? [])->keyBy('role_key');
        $person = function (string $role) use ($by, $signed) {
            if (! isset($by[$role]) && ! isset($signed[$role])) {
                return null;
            }
            $sig = $signed[$role] ?? null;

            return [
                'role' => $role,
                'name' => $sig['name'] ?? $by[$role]['name'],
                'title' => $by[$role]['title'] ?? ucwords(str_replace('_', ' ', $role)),
                'sig' => $sig,
            ];
        };

        $checked = [];
        foreach (self::CHECKED[$key] ?? self::STANDARD_CHECKED as $row) {
            $people = array_values(array_filter(array_map($person, $row)));
            $people !== [] && $checked[] = $people;
        }

        $adviser = $signed['adviser'] ?? null;

        // Subject teachers (Summary of Grading Sheet): their own drawn signature once signed, else a blank line under the roster name.
        $subjectTeachers = array_map(function ($t, $i) use ($signed) {
            $key = $t['user_id'] ? ScmSigningService::teacherKey((int) $t['user_id']) : 'teacher:none:'.$i;
            $sig = $t['user_id'] ? ($signed[$key] ?? null) : null;

            return ['key' => $key, 'name' => $sig['name'] ?? ($t['user_id'] ? $t['name'] : ''), 'title' => implode(', ', $t['subjects']), 'sig' => $sig];
        }, $teachers, array_keys($teachers));

        return [
            'prepared' => ['name' => $adviser['name'] ?? (string) ($vm['meta']['adviser'] ?? ''), 'title' => 'Homeroom Adviser', 'sig' => $adviser],
            'checked' => $checked,
            'teachers' => $subjectTeachers,
        ];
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
