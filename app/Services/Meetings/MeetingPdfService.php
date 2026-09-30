<?php

namespace App\Services\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingMinutes;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class MeetingPdfService
{
    /** Shared by the PDF and Word exports so both carry identical content. */
    public function viewData(Meeting $meeting, MeetingMinutes $minutes, bool $withTranscript): array
    {
        $minutes->loadMissing('actionItems.owner:id,name');

        return [
            'meeting' => $meeting->loadMissing('organizer:id,name'),
            'minutes' => $minutes,
            'content' => $minutes->content,
            'draft' => ! $minutes->isApproved(),
            'attendees' => $meeting->attendees()->orderBy('name')->pluck('name')->all(),
            'actions' => $minutes->actionItems->map(fn ($a) => [
                'task' => $a->task,
                'owner' => $a->owner?->name ?? $a->owner_name ?? '—',
                'due' => $a->due_date?->format('F j, Y') ?? '—',
            ])->all(),
            'transcript' => $withTranscript ? $meeting->segments()->get()->map(function ($s) use ($meeting) {
                $sec = intdiv($s->start_ms, 1000);

                return [
                    'time' => ($sec >= 3600 ? intdiv($sec, 3600).':'.str_pad((string) intdiv($sec % 3600, 60), 2, '0', STR_PAD_LEFT) : intdiv($sec, 60))
                        .':'.str_pad((string) ($sec % 60), 2, '0', STR_PAD_LEFT),
                    'speaker' => $meeting->speakerLabel($s->speaker_label),
                    'text' => $s->text,
                ];
            })->all() : [],
        ];
    }

    public function render(Meeting $meeting, MeetingMinutes $minutes, bool $withTranscript): string
    {
        $data = $this->viewData($meeting, $minutes, $withTranscript);
        $html = view('meetings.minutes-pdf', $data)->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 20,
            'margin_right' => 20,
            'margin_top' => 42,
            'margin_bottom' => 22,
            'margin_header' => 0,
            'margin_footer' => 0,
            'tempDir' => sys_get_temp_dir(),
            'fontdata' => (new FontVariables())->getDefaults()['fontdata'],
            'fontDir' => (new ConfigVariables())->getDefaults()['fontDir'],
        ]);

        $mpdf->SetTitle('Minutes — '.$meeting->title);
        $mpdf->SetHTMLHeader('<div style="margin:0;padding:0;"><img src="'.public_path('images/report_header.jpeg').'" style="width:100%;display:block;" /></div>');
        $mpdf->SetHTMLFooter('<div style="margin:0;padding:0;"><img src="'.public_path('images/report_footer.jpeg').'" style="width:100%;display:block;" /></div>');

        if ($data['draft']) {
            $mpdf->SetWatermarkText('DRAFT', 0.08);
            $mpdf->showWatermarkText = true;
        }

        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }
}
