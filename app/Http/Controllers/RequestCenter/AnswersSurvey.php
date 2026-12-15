<?php

namespace App\Http\Controllers\RequestCenter;

use App\Models\RequestCenter\RecordRequest;
use App\Services\RequestCenter\SurveyRecorder;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The survey page, shared by outside requesters, students and personnel. */
trait AnswersSurvey
{
    protected function surveyPage(RecordRequest $record, string $submitUrl, ?string $backUrl)
    {
        abort_unless($record->status === 'released', 409, 'The survey opens once your document is released.');

        return Inertia::render('RequestCenter/Public/Survey', [
            'subject' => "Request {$record->number}",
            'internal' => $record->series === 'I',
            'answered' => app(SurveyRecorder::class)->answered($record),
            'submitUrl' => $submitUrl,
            'backUrl' => $backUrl,
        ]);
    }

    protected function saveSurvey(Request $request, RecordRequest $record)
    {
        app(SurveyRecorder::class)->record($record, $request->validate(SurveyRecorder::rules()));

        return back()->with('success', 'Thank you for your feedback.');
    }
}
