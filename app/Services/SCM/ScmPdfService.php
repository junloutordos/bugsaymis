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

        $html = view('scm.packet', [
            'vm' => $vm, 'keys' => $keys, 'tables' => ScmDocumentTables::forViewModel($vm), 'signatures' => $signatures,
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => in_array($keys[0], ScmDocuments::LANDSCAPE, true) ? 'A4-L' : 'A4',
            'margin_top' => 12, 'margin_bottom' => 14, 'margin_left' => 12, 'margin_right' => 12,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle('SCM Documents — Grade '.$vm['meta']['level'].' '.$vm['meta']['section'].' — '.$vm['meta']['quarter_label']);
        $mpdf->SetHTMLFooter('<div style="text-align:right;font-size:7pt;color:#4b5563;">Page {PAGENO} of {nb}</div>');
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
}
