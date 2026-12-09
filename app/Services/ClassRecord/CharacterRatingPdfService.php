<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use App\Services\SCM\Documents\BehaviorDocuments;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Print / export of ONE subject teacher's Character Rating sheet for a class-record quarter: official
 * letterhead + footer, student × trait table, legend, and the teacher's PIN-backed digital signature
 * (blank + "DRAFT" marker while the sheet is unsigned). Draft sheets may be printed.
 */
class CharacterRatingPdfService
{
    private const QUARTERS = ['', 'First', 'Second', 'Third', 'Fourth'];

    public function __construct(
        private readonly CharacterRatingService $ratings,
        private readonly CharacterSheetSigningService $signing,
        private readonly DigitalSignatureService $signatures,
        private readonly PersonNameFormatter $names,
    ) {}

    /** @return array<string,mixed> everything the PDF and the workbook print */
    public function data(ClassRecord $record, ClassRecordQuarter $quarter, int $raterId): array
    {
        $record->loadMissing('schoolYear', 'section');
        $teacher = User::find($raterId);
        $mine = $this->ratings->mine($quarter, $raterId);
        $submission = $this->ratings->submission($quarter, $raterId);
        $sig = $this->signing->current($submission);

        $rows = $this->ratings->students($quarter)->values()->map(fn ($s, $i) => [
            'no' => $i + 1, 'name' => $s->full_name, 'sex' => $s->sex,
            'traits' => array_map(fn ($t) => $mine[$s->id][$t['code']] ?? null, BehaviorDocuments::TRAITS),
        ])->all();

        $signed = null;
        if ($sig && $sig->signer) {
            $url = route('document.verify', $sig->verification_token);
            \App\Services\Signature\SignedPdfRegistry::tagToken($sig->verification_token);
            $signed = [
                'image' => $this->signatures->getSignatureDataUri($sig->signer),
                'signed_at' => $sig->signed_at,
                'name' => $this->names->formal($sig->signer),
                'url' => $url,
                'qr' => base64_encode(QrCode::format('svg')->size(90)->margin(1)->generate($url)),
            ];
        }

        return [
            'record' => $record, 'quarter' => $quarter,
            'qLabel' => self::QUARTERS[$quarter->quarter] ?? (string) $quarter->quarter,
            'schoolYear' => $record->schoolYear?->name,
            'teacherName' => $teacher ? $this->names->formal($teacher) : '—',
            'traits' => BehaviorDocuments::TRAITS,
            'rows' => $rows,
            'status' => $submission?->status ?? 'draft',
            'signed' => $signed,
            'generatedAt' => now()->timezone('Asia/Manila')->format('F j, Y g:i A'),
        ];
    }

    public function pdf(ClassRecord $record, ClassRecordQuarter $quarter, int $raterId): string
    {
        $data = $this->data($record, $quarter, $raterId);
        $headerPath = public_path('images/report_header.jpeg');
        $footerPath = public_path('images/report_footer.jpeg');
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 210) + 3 : 35;
        $footerMm = ($fInfo ? round(($fInfo[1] / $fInfo[0]) * 210) + 3 : 25) + 4;

        \App\Support\MemoryLimit::atLeast('256M');
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'P',
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => $headerMm, 'margin_bottom' => $footerMm,
            'margin_header' => 0, 'margin_footer' => 0, 'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter(
            '<div style="width:100%;"><img src="'.$footerPath.'" style="width:100%; display:block;">'
            .'<div style="text-align:right; font-size:6.5pt; color:#94a3b8; padding:1mm 10mm 0;">Generated on '.$data['generatedAt'].' &middot; Page {PAGENO} of {nbpg}</div></div>'
        );
        $mpdf->SetTitle('Character Rating — '.$record->subject_name.' — '.$record->year_level_section.' — '.$data['qLabel'].' Quarter');
        $mpdf->WriteHTML(view('class-record.character-rating-pdf', $data)->render());

        return $mpdf->Output('', 'S');
    }

    public function xlsx(ClassRecord $record, ClassRecordQuarter $quarter, int $raterId): string
    {
        $d = $this->data($record, $quarter, $raterId);
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setTitle('Character Rating');
        $ws->setCellValue('A1', 'CHARACTER RATING — '.strtoupper($d['qLabel']).' QUARTER, SY '.$d['schoolYear']);
        $ws->setCellValue('A2', 'Subject: '.$record->subject_name.'   Section: '.$record->year_level_section);
        $ws->setCellValue('A3', 'Subject Teacher: '.$d['teacherName'].($d['signed'] ? '' : '   [DRAFT — not yet signed]'));
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(13);

        $head = 5;
        $ws->setCellValue('A'.$head, 'No.');
        $ws->setCellValue('B'.$head, 'Student');
        foreach ($d['traits'] as $i => $t) {
            $ws->setCellValue(chr(67 + $i).$head, $t['code']);
        }
        $r = $head;
        foreach ($d['rows'] as $row) {
            $r++;
            $ws->setCellValue('A'.$r, $row['no']);
            $ws->setCellValue('B'.$r, $row['name']);
            foreach ($row['traits'] as $i => $v) {
                $ws->setCellValue(chr(67 + $i).$r, $v ?? '');
            }
        }
        $ws->getStyle("A{$head}:I{$head}")->applyFromArray([
            'font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
        ]);
        $ws->getStyle("A{$head}:I{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $ws->getStyle("C{$head}:I{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getColumnDimension('A')->setWidth(6);
        $ws->getColumnDimension('B')->setWidth(40);
        foreach (range('C', 'I') as $c) {
            $ws->getColumnDimension($c)->setWidth(7);
        }

        $r += 2;
        $ws->setCellValue('A'.$r, 'Legend: E = Excellent · VG = Very Good · NI = Needs Improvement');
        foreach ($d['traits'] as $t) {
            $r++;
            $ws->setCellValue('A'.$r, $t['code'].' — '.$t['name']);
        }
        $r += 2;
        if ($d['signed']) {
            $ws->setCellValue('A'.$r, 'Digitally signed by '.$d['signed']['name'].' on '.$d['signed']['signed_at']->timezone('Asia/Manila')->format('F j, Y g:i A'));
            $ws->setCellValue('A'.($r + 1), 'Verify: '.$d['signed']['url']);
        } else {
            $ws->setCellValue('A'.$r, 'DRAFT — this sheet has not been signed yet. Sign it by marking it complete in the class record.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'crc');
        IOFactory::createWriter($book, 'Xlsx')->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    public function filename(ClassRecord $record, ClassRecordQuarter $quarter, string $ext): string
    {
        $subject = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $record->subject_name);
        $section = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $record->year_level_section);

        return "Character_Rating_{$subject}_{$section}_Q{$quarter->quarter}.{$ext}";
    }
}
