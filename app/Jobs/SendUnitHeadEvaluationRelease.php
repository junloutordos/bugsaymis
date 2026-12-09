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
 * student comments. $version is the notice number reserved at dispatch (see DeliveryLog::queue); null = derive.
 */
class SendUnitHeadEvaluationRelease implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $periodId, public int $headId, public ?int $version = null) {}

    public function handle(ReportService $reports): void
    {
        $period = Period::findOrFail($this->periodId);
        $head = User::findOrFail($this->headId);
        $log = app(DeliveryLog::class);

        $teacherIds = $this->resolveTeacherIds($period);
        $released = (int) Result::where('period_id', $period->id)->whereIn('teacher_id', $teacherIds)
            ->whereNotNull('released_at')->max('release_version');
        $version = $this->version ?? $released;
        if ($teacherIds === [] || $released === 0) {
            $log->record($period->id, $head->id, 'unit_head', max($version, 1), 'skipped', 'Nothing released for this recipient.');

            return;
        }
        if ($log->isSent($period->id, $head->id, 'unit_head', $version)) {
            return; // a retried job must never notify twice
        }

        $stats = $reports->unitReleaseStats($period, $teacherIds);
        $pdf = \App\Services\Signature\SignedPdfRegistry::capture(fn () => $reports->consolidatedPdf($period, null, true, false, $teacherIds));
        Storage::disk('s3')->put("teacher-evaluations/{$period->id}/unit/{$head->id}/unit-summary-v{$version}.pdf", $pdf);

        // A CID Chief receiving teachers with no unit head is not a unit head: the unit page would be empty for them.
        $url = app(UnitResolver::class)->isUnitHead($head)
            ? url("/unit-evaluations/{$period->id}")
            : url("/cid/teacher-evaluations/{$period->id}");

        NotificationService::notifyUser(
            $head, 'Teacher Evaluation', $period->name, $version > 1 ? 'Unit results updated' : 'Unit results released', $url,
        );

        if (! $head->email) {
            $log->record($period->id, $head->id, 'unit_head', $version, 'skipped');

            return;
        }

        $error = null;
        try {
            Mail::to($head->email)->send(new TeacherEvaluationUnitReleasedMail($period, $head, $pdf, $version, $stats, $url));
        } catch (\Throwable $e) {
            logger()->error('Unit head evaluation email failed', ['head_id' => $head->id, 'error' => $e->getMessage()]);
            $error = $e->getMessage();
        }
        // Outside the mail try/catch: a logging problem must never turn a delivered email into "failed".
        $log->record($period->id, $head->id, 'unit_head', $version, $error === null ? 'sent' : 'failed', $error);
    }

    /** Called when the job itself dies (PDF, S3, timeout): the delivery list must show it, not just failed_jobs. */
    public function failed(\Throwable $e): void
    {
        app(DeliveryLog::class)->record($this->periodId, $this->headId, 'unit_head', max((int) $this->version, 1), 'failed', $e->getMessage());
    }

    /** @return list<int> */
    private function resolveTeacherIds(Period $period): array
    {
        $all = Result::where('period_id', $period->id)->whereNotNull('released_at')->pluck('teacher_id')->unique()->all();

        return app(UnitResolver::class)->headsFor($all)[$this->headId] ?? [];
    }
}
