<?php

namespace App\Services\ClassRecord;

use App\Models\FacultyLoading\SchoolYear;
use Carbon\Carbon;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** PDF (official letterhead, A4 landscape) and Excel exports of the Plotting Monitoring report. */
class WatPlottingMonitorExport
{
    public const HABITS = [
        'consistently_early' => 'Consistently early',
        'on_track' => 'On track',
        'occasionally_late' => 'Occasionally late',
        'usually_late' => 'Usually late',
        'not_enough_data' => 'Not enough data',
        'no_plots' => 'No plots',
    ];

    public const STATUSES = [
        WatPlottingMonitorService::STATUS_ADVANCE => 'Advance',
        WatPlottingMonitorService::STATUS_ON_TIME => 'On time',
        WatPlottingMonitorService::STATUS_LATE => 'Late',
        WatPlottingMonitorService::STATUS_EXCUSED => 'Revision / admin',
    ];

    private const PDF_DETAIL_LIMIT = 400;

    public static function lateness(array $plot): string
    {
        $h = abs((int) $plot['delta_hours']);
        $span = $h >= 48 ? intdiv($h, 24).' d' : $h.' h';

        return match ($plot['status']) {
            WatPlottingMonitorService::STATUS_LATE => "{$span} after",
            WatPlottingMonitorService::STATUS_EXCUSED => $plot['delta_hours'] > 0 ? "{$span} after" : "{$span} before",
            default => "{$span} before",
        };
    }

    public function pdf(SchoolYear $sy, array $report, string $scopeLabel): StreamedResponse
    {
        $plots = $report['plots']->sortBy([['teacher_id', 'asc'], ['activity_date', 'asc']])->values();
        $teacherNames = collect($report['teachers'])->pluck('name', 'teacher_id');

        $html = view('class-record.wat-monitoring-pdf', [
            'schoolYear' => $sy->name,
            'report' => $report,
            'scopeLabel' => $scopeLabel,
            'habits' => self::HABITS,
            'statuses' => self::STATUSES,
            'detail' => $plots->count() <= self::PDF_DETAIL_LIMIT ? $plots : null,
            'detailCount' => $plots->count(),
            'teacherNames' => $teacherNames,
            'rules' => [
                'advance' => WatPlottingMonitorService::ADVANCE_DAYS,
                'late' => (int) WatPlottingMonitorService::USUALLY_LATE_ABOVE,
                'min' => WatPlottingMonitorService::MIN_PLOTS,
            ],
        ])->render();

        $headerPath = public_path('images/report_header_landscape.jpg');
        $footerPath = public_path('images/report_footer_landscape.jpg');
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 297) + 3 : 28;
        $footerMm = ($fInfo ? round(($fInfo[1] / $fInfo[0]) * 297) + 3 : 28) + 4;
        $generatedAt = now()->timezone('Asia/Manila')->format('F j, Y g:i A');

        \App\Support\MemoryLimit::atLeast('256M');

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'L',
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => $headerMm, 'margin_bottom' => $footerMm,
            'margin_header' => 0, 'margin_footer' => 0, 'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter(
            '<div style="width:100%;"><img src="'.$footerPath.'" style="width:100%; display:block;">'
            .'<div style="text-align:right; font-size:6.5pt; color:#94a3b8; padding:1mm 10mm 0;">'
            .'Generated on '.$generatedAt.' &middot; Page {PAGENO} of {nbpg}</div></div>'
        );
        $mpdf->SetTitle('Plotting Monitoring Report — '.$report['period']['label']);
        $mpdf->WriteHTML($html);
        $bytes = $mpdf->Output('', 'S');

        $filename = 'Plotting_Monitoring_'.preg_replace('/[^A-Za-z0-9_-]/', '_', $report['period']['label']).'.pdf';

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    public function xlsx(SchoolYear $sy, array $report): StreamedResponse
    {
        $book = new Spreadsheet;
        $summary = $book->getActiveSheet()->setTitle('Teacher summary');
        $summary->fromArray(['Plotting Monitoring — '.$report['period']['label'].' (SY '.$sy->name.')'], null, 'A1');
        $summary->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $head = ['Teacher', 'Plots', 'Advance', 'On time', 'Late', 'Revision / admin', '% Advance', '% On time', '% Late',
            'Avg hours late', 'Avg days early', 'Habit', 'Sections plotted', 'Sections taught', 'All sections plotted', 'Last plotted'];
        $summary->fromArray($head, null, 'A3');
        $row = 4;
        foreach ($report['teachers'] as $t) {
            $summary->fromArray([
                $t['name'], $t['total'], $t['advance'], $t['on_time'], $t['late'], $t['excused'],
                $t['advance_pct'], $t['on_time_pct'], $t['late_pct'], $t['avg_late_hours'], $t['avg_lead_days'],
                self::HABITS[$t['habit']] ?? $t['habit'], $t['coverage']['sections_plotted'], $t['coverage']['sections_total'],
                $t['coverage']['sections_total'] ? ($t['coverage']['complete'] ? 'Yes' : 'No') : '—',
                $t['last_plotted_at'] ? Carbon::parse($t['last_plotted_at'])->timezone('Asia/Manila')->format('Y-m-d H:i') : '',
            ], null, 'A'.$row++);
        }
        $this->styleHeader($summary, 'A3:P3');

        $log = $book->createSheet()->setTitle('Plot log');
        $log->fromArray(['Teacher', 'Subject', 'Section', 'Assessment', 'Category', 'Quarter', 'Implementation date',
            'Plotted at', 'Deadline', 'Status', 'Timing'], null, 'A1');
        $names = collect($report['teachers'])->pluck('name', 'teacher_id');
        $r = 2;
        foreach ($report['plots']->sortBy([['teacher_id', 'asc'], ['activity_date', 'asc']]) as $p) {
            $log->fromArray([
                $names[$p['teacher_id']] ?? $p['teacher_id'], $p['subject'], $p['section'], $p['title'], $p['category'], 'Q'.$p['quarter'],
                $p['activity_date'], $p['plotted_ts']->timezone('Asia/Manila')->format('Y-m-d H:i'),
                $p['deadline_ts']->timezone('Asia/Manila')->format('Y-m-d H:i'),
                self::STATUSES[$p['status']] ?? $p['status'], self::lateness($p),
            ], null, 'A'.$r++);
        }
        $this->styleHeader($log, 'A1:K1');

        $gaps = $book->createSheet()->setTitle('Section coverage');
        $gaps->fromArray(['Teacher', 'Subject', 'Sections taught', 'Sections plotted', 'Not plotted at all', 'Mismatched days'], null, 'A1');
        $g = 2;
        foreach ($report['teachers'] as $t) {
            foreach ($t['coverage']['subjects'] as $s) {
                $gaps->fromArray([$t['name'], $s['subject'], $s['sections_total'], $s['sections_plotted'],
                    implode(', ', $s['missing_sections']), implode("\n", $s['gaps'])], null, 'A'.$g++);
            }
        }
        $this->styleHeader($gaps, 'A1:F1');

        foreach ([$summary, $log, $gaps] as $sheet) {
            foreach (range('A', 'P') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }
        }

        $filename = 'Plotting_Monitoring_'.preg_replace('/[^A-Za-z0-9_-]/', '_', $report['period']['label']).'.xlsx';

        return new StreamedResponse(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function styleHeader($sheet, string $range): void
    {
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1E293B');
    }
}
