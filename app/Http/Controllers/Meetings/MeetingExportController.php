<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Services\Meetings\MeetingPdfService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MeetingExportController extends Controller
{
    public function pdf(Request $request, Meeting $meeting, MeetingPdfService $pdf)
    {
        $this->authorize('view', $meeting);
        $minutes = $meeting->minutes()->first();
        abort_unless($minutes, 404, 'There are no minutes to export yet.');

        MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'export']);

        $bytes = $pdf->render($meeting, $minutes, $request->boolean('transcript'));
        $name = 'Minutes - '.Str::limit(preg_replace('/[^\w\- ]+/u', '', $meeting->title), 60, '').' - '.$meeting->started_at->format('Y-m-d').'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function docx(Request $request, Meeting $meeting, \App\Services\Meetings\MeetingDocxService $docx)
    {
        $this->authorize('view', $meeting);
        $minutes = $meeting->minutes()->first();
        abort_unless($minutes, 404, 'There are no minutes to export yet.');

        MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'export']);

        $path = $docx->render($meeting, $minutes, $request->boolean('transcript'));
        $name = 'Minutes - '.Str::limit(preg_replace('/[^\w\- ]+/u', '', $meeting->title), 60, '').' - '.$meeting->started_at->format('Y-m-d').'.docx';

        return response()->download($path, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend(true);
    }
}
