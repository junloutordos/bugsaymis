<?php

namespace App\Jobs;

use App\Mail\TeacherEvaluationReleasedMail;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\TeacherEvaluation\DeliveryLog;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/** One job per teacher so a failure for one teacher never blocks the others. */
class SendTeacherEvaluationRelease implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $periodId, public int $teacherId) {}

    public function handle(ReportService $reports): void
    {
        $period = Period::findOrFail($this->periodId);
        $teacher = User::findOrFail($this->teacherId);
        $version = (int) Result::where('period_id', $period->id)->where('teacher_id', $teacher->id)
            ->whereNotNull('released_at')->max('release_version');
        if ($version === 0) {
            return; // nothing released for this teacher
        }

        $pdf = $reports->teacherPacketPdf($period, $teacher, true);
        Storage::disk('s3')->put("teacher-evaluations/{$period->id}/{$teacher->id}/results-v{$version}.pdf", $pdf);

        NotificationService::notifyUser(
            $teacher, 'Teacher Evaluation', $period->name, 'Results released',
            url("/my-evaluations/{$period->id}"),
        );

        $log = app(DeliveryLog::class);
        if (! $teacher->email) {
            $log->record($period->id, $teacher->id, 'teacher', $version, 'skipped');

            return;
        }

        try {
            $data = $reports->teacherSummaryData($period, $teacher, true);
            $summary = ['overall' => $data['overall'], 'subjects' => collect($data['rows'])->pluck('subject')->filter()->values()->all()];
            Mail::to($teacher->email)->send(new TeacherEvaluationReleasedMail($period, $teacher, $pdf, $version, $summary));
            $log->record($period->id, $teacher->id, 'teacher', $version, 'sent');
        } catch (\Throwable $e) {
            logger()->error('Teacher evaluation email failed', ['teacher_id' => $teacher->id, 'error' => $e->getMessage()]);
            $log->record($period->id, $teacher->id, 'teacher', $version, 'failed', $e->getMessage());
        }
    }
}
