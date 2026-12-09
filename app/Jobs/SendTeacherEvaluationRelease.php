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

    /** $version is the notice number reserved at dispatch (DeliveryLog::queue); null = derive from the released results. */
    public function __construct(public int $periodId, public int $teacherId, public ?int $version = null) {}

    public function handle(ReportService $reports): void
    {
        $period = Period::findOrFail($this->periodId);
        $teacher = User::findOrFail($this->teacherId);
        $log = app(DeliveryLog::class);
        $released = (int) Result::where('period_id', $period->id)->where('teacher_id', $teacher->id)
            ->whereNotNull('released_at')->max('release_version');
        $version = $this->version ?? $released;
        if ($released === 0) {
            $log->record($period->id, $teacher->id, 'teacher', max($version, 1), 'skipped', 'Nothing released for this recipient.');

            return;
        }
        if ($log->isSent($period->id, $teacher->id, 'teacher', $version)) {
            return; // a retried job must never notify twice
        }

        $pdf = \App\Services\Signature\SignedPdfRegistry::capture(fn () => $reports->teacherPacketPdf($period, $teacher, true));
        Storage::disk('s3')->put("teacher-evaluations/{$period->id}/{$teacher->id}/results-v{$version}.pdf", $pdf);

        NotificationService::notifyUser(
            $teacher, 'Teacher Evaluation', $period->name, 'Results released',
            url("/my-evaluations/{$period->id}"),
        );

        if (! $teacher->email) {
            $log->record($period->id, $teacher->id, 'teacher', $version, 'skipped');

            return;
        }

        $error = null;
        try {
            $data = $reports->teacherSummaryData($period, $teacher, true);
            $summary = ['overall' => $data['overall'], 'subjects' => collect($data['rows'])->pluck('subject')->filter()->values()->all(),
                'signed_by' => $reports->signatureLine($data['release_signatures'])['name'] ?? null, 'signed_at' => $reports->signatureLine($data['release_signatures'])['signed_at'] ?? null];
            Mail::to($teacher->email)->send(new TeacherEvaluationReleasedMail($period, $teacher, $pdf, $version, $summary));
        } catch (\Throwable $e) {
            logger()->error('Teacher evaluation email failed', ['teacher_id' => $teacher->id, 'error' => $e->getMessage()]);
            $error = $e->getMessage();
        }
        // Outside the mail try/catch: a logging problem must never turn a delivered email into "failed".
        $log->record($period->id, $teacher->id, 'teacher', $version, $error === null ? 'sent' : 'failed', $error);
    }

    /** Called when the job itself dies (PDF, S3, timeout): the delivery list must show it, not just failed_jobs. */
    public function failed(\Throwable $e): void
    {
        app(DeliveryLog::class)->record($this->periodId, $this->teacherId, 'teacher', max((int) $this->version, 1), 'failed', $e->getMessage());
    }
}
