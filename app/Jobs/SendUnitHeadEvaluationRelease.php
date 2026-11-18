<?php

namespace App\Jobs;

use App\Mail\TeacherEvaluationUnitReleasedMail;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\TeacherEvaluation\DeliveryLog;
use App\Services\TeacherEvaluation\ReportService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * One job per unit head (or CID Chief for teachers with no unit head) so one failure never blocks the others.
 * The PDF covers every released teacher resolved to this head (not just the latest batch) and never carries
 * student comments.
 */
class SendUnitHeadEvaluationRelease implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $periodId, public int $headId) {}

    public function handle(ReportService $reports): void
    {
        $period = Period::findOrFail($this->periodId);
        $head = User::findOrFail($this->headId);

        $teacherIds = $this->resolveTeacherIds($period);
        $version = (int) Result::where('period_id', $period->id)->whereIn('teacher_id', $teacherIds)
            ->whereNotNull('released_at')->max('release_version');
        if ($teacherIds === [] || $version === 0) {
            return; // nothing released for this head's teachers
        }

        $stats = $reports->unitReleaseStats($period, $teacherIds);
        $pdf = $reports->consolidatedPdf($period, null, true, false, $teacherIds);
        Storage::disk('s3')->put("teacher-evaluations/{$period->id}/unit/{$head->id}/unit-summary-v{$version}.pdf", $pdf);

        NotificationService::notifyUser(
            $head, 'Teacher Evaluation', $period->name, $version > 1 ? 'Unit results updated' : 'Unit results released',
            url("/unit-evaluations/{$period->id}"),
        );

        $log = app(DeliveryLog::class);
        if (! $head->email) {
            $log->record($period->id, $head->id, 'unit_head', $version, 'skipped');

            return;
        }

        try {
            Mail::to($head->email)->send(new TeacherEvaluationUnitReleasedMail($period, $head, $pdf, $version, $stats));
            $log->record($period->id, $head->id, 'unit_head', $version, 'sent');
        } catch (\Throwable $e) {
            logger()->error('Unit head evaluation email failed', ['head_id' => $head->id, 'error' => $e->getMessage()]);
            $log->record($period->id, $head->id, 'unit_head', $version, 'failed', $e->getMessage());
        }
    }

    /** @return list<int> */
    private function resolveTeacherIds(Period $period): array
    {
        $all = Result::where('period_id', $period->id)->whereNotNull('released_at')->pluck('teacher_id')->unique()->all();

        return app(UnitResolver::class)->headsFor($all)[$this->headId] ?? [];
    }
}
