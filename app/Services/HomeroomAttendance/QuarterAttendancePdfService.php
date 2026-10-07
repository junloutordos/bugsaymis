<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\PersonNameFormatter;
use Carbon\Carbon;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Landscape A4 printout of one quarter's attendance grid (Daily, Flag
 * Ceremony, Flag Retreat or Activities) — the paper copy the adviser signs
 * and the coordinator checks, matching what's on screen.
 */
class QuarterAttendancePdfService
{
    public function __construct(private PersonNameFormatter $nameFormatter)
    {
    }

    /**
     * @param  array<int, array{label:string, sub?:string}>  $columns  header cells (sub = small second line)
     * @param  array<int, array{name:string, sex:?string, cells:array<int,string>, totals:array<int,string>}>  $rows
     * @param  array<int, string>  $totalHeaders
     */
    public function render(
        string $title,
        Section $section,
        SchoolYear $sy,
        int $quarter,
        array $columns,
        array $rows,
        array $totalHeaders,
        ?User $adviser,
        string $filenameStem,
        ?string $note = null,
    ): StreamedResponse {
        $html = view('homeroom-attendance.quarter-attendance-pdf', [
            'title'        => $title,
            'section'      => $section,
            'schoolYear'   => $sy,
            'quarterLabel' => $quarter === QuarterService::UNASSIGNED ? 'Unassigned dates' : "Quarter {$quarter}",
            'columns'      => $columns,
            'boys'         => array_values(array_filter($rows, fn ($r) => strtoupper((string) $r['sex']) === 'MALE' || strtoupper((string) $r['sex']) === 'M')),
            'girls'        => array_values(array_filter($rows, fn ($r) => ! in_array(strtoupper((string) $r['sex']), ['MALE', 'M'], true))),
            'totalHeaders' => $totalHeaders,
            'adviserName'  => $adviser ? $this->nameFormatter->formal($adviser) : null,
            'note'         => $note,
            'printedOn'    => Carbon::now()->translatedFormat('F j, Y'),
        ])->render();

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'orientation'   => 'L',
            'margin_top'    => 10,
            'margin_bottom' => 10,
            'margin_left'   => 8,
            'margin_right'  => 8,
            'tempDir'       => sys_get_temp_dir(),
        ]);

        $mpdf->SetTitle($title.' — '.$section->sectionname);
        $mpdf->WriteHTML($html);

        $pdfBytes = $mpdf->Output('', 'S');
        $filename = $filenameStem.'_'.$section->sectionname.'_Q'.$quarter.'.pdf';

        return new StreamedResponse(function () use ($pdfBytes) {
            echo $pdfBytes;
        }, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.str_replace(['"', '/', '\\'], '', $filename).'"',
            'Content-Length'      => strlen($pdfBytes),
        ]);
    }
}
