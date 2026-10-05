<?php

namespace App\Services\Reports;

use App\Models\Division;
use App\Models\User;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportService
{
    public function filename(ReportDefinition $definition, string $ext): string
    {
        return $definition->key().'_'.now()->format('Y-m-d').'.'.$ext;
    }

    public function csv(ReportDefinition $definition, ReportResult $result, array $filters, User $viewer): StreamedResponse
    {
        $columns = $result->columns;

        return new StreamedResponse(function () use ($columns, $result) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens it correctly
            fputcsv($out, array_column($columns, 'label'));
            foreach ($result->rows as $row) {
                fputcsv($out, array_map(fn ($c) => $this->safeCell($row[$c['key']] ?? null), $columns));
            }
            fclose($out);
        }, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($definition, 'csv').'"',
        ]);
    }

    public function xlsx(ReportDefinition $definition, ReportResult $result, array $filters, User $viewer): StreamedResponse
    {
        $columns = $result->columns;

        $sheet = new Spreadsheet;
        $ws = $sheet->getActiveSheet();
        $ws->setTitle(mb_substr($definition->title(), 0, 31));
        $ws->fromArray([array_column($columns, 'label')], null, 'A1');

        $r = 2;
        foreach ($result->rows as $row) {
            foreach ($columns as $i => $c) {
                $value = $this->safeCell($row[$c['key']] ?? null);
                // Explicit types keep strings as strings (no formula evaluation).
                $coord = Coordinate::stringFromColumnIndex($i + 1).$r;
                if (is_int($value) || is_float($value)) {
                    $ws->setCellValueExplicit($coord, $value, DataType::TYPE_NUMERIC);
                } else {
                    $ws->setCellValueExplicit($coord, (string) $value, DataType::TYPE_STRING);
                }
            }
            $r++;
        }
        $lastCol = Coordinate::stringFromColumnIndex(max(1, count($columns)));
        $ws->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        foreach (range(1, max(1, count($columns))) as $i) {
            $ws->getColumnDimensionByColumn($i)->setAutoSize(true);
        }

        return new StreamedResponse(function () use ($sheet) {
            (new Xlsx($sheet))->save('php://output');
        }, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($definition, 'xlsx').'"',
        ]);
    }

    public function pdf(ReportDefinition $definition, ReportResult $result, array $filters, User $viewer): StreamedResponse
    {
        $landscape = count($result->columns) > 6;
        $suffix = $landscape ? '_landscape.jpg' : '.jpeg';
        $headerPath = public_path('images/report_header'.$suffix);
        $footerPath = public_path('images/report_footer'.$suffix);

        $marginX = 15;
        $printableMm = ($landscape ? 297 : 210) - 2 * $marginX;
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * $printableMm) + 3 : 28;
        $footerMm = $fInfo ? round(($fInfo[1] / $fInfo[0]) * $printableMm) + 3 : 28;

        $html = view('reports.pdf', [
            'definition' => $definition,
            'result'     => $result,
            'filters'    => $this->describeFilters($definition, $filters),
            'viewer'     => $viewer,
            'generated'  => now()->format('F j, Y g:i A'),
        ])->render();

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => $landscape ? 'A4-L' : 'A4',
            'margin_left'   => $marginX,
            'margin_right'  => $marginX,
            'margin_top'    => $headerMm,
            'margin_bottom' => $footerMm + 6,
            'margin_header' => 0,
            'margin_footer' => 0,
            'tempDir'       => sys_get_temp_dir(),
        ]);
        if (is_file($headerPath)) {
            $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%;display:block;">');
        }
        $mpdf->SetHTMLFooter(
            '<div style="text-align:right;font-size:8pt;color:#64748b;">Page {PAGENO} of {nbpg}</div>'
            .(is_file($footerPath) ? '<img src="'.$footerPath.'" style="width:100%;display:block;">' : '')
        );
        $mpdf->SetTitle($definition->title());
        $mpdf->WriteHTML($html);
        $bytes = $mpdf->Output('', 'S');

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($definition, 'pdf').'"',
        ]);
    }

    /** Prefix a quote so spreadsheet apps treat text starting with a formula character as text. */
    private function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }

    /** @return array<int,array{label:string,value:string}> */
    private function describeFilters(ReportDefinition $definition, array $filters): array
    {
        $lines = [];
        if ($definition->usesDateRange() && isset($filters['date_from'], $filters['date_to'])) {
            $lines[] = ['label' => 'Period', 'value' => ReportFormatter::format($filters['date_from'], 'date').' – '.ReportFormatter::format($filters['date_to'], 'date')];
        }
        if (! empty($filters['division_id'])) {
            $lines[] = ['label' => 'Division', 'value' => (string) (Division::find($filters['division_id'])?->division_name ?? $filters['division_id'])];
        }
        foreach ($definition->filters() as $filter) {
            $value = $filters[$filter['name']] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $label = collect($filter['options'] ?? [])->firstWhere('value', $value)['label'] ?? $value;
            $lines[] = ['label' => $filter['label'], 'value' => (string) $label];
        }

        return $lines;
    }
}
