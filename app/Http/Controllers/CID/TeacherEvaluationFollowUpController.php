<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\BoardService;
use App\Services\TeacherEvaluation\ConferenceService;
use App\Services\TeacherEvaluation\FilingService;
use App\Services\TeacherEvaluation\FollowUpPresenter;
use App\Services\TeacherEvaluation\IncompleteFilingException;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;

class TeacherEvaluationFollowUpController extends Controller
{
    public function __construct(
        private BoardService $board,
        private FollowUpPresenter $presenter,
        private ConferenceService $conferences,
        private PlanService $plans,
        private FilingService $filing,
    ) {}

    public function board(Period $period): JsonResponse
    {
        return response()->json($this->board->build($period));
    }

    public function detail(Request $request, Period $period, User $teacher): JsonResponse
    {
        abort_unless(Result::where('period_id', $period->id)->where('teacher_id', $teacher->id)->exists(), 404);

        return response()->json($this->presenter->detail($period, $teacher, $request->user(), true));
    }

    public function schedule(Request $request, Period $period, Conference $conference): JsonResponse
    {
        abort_unless($conference->period_id === $period->id, 404);
        $d = $request->validate(['scheduled_at' => 'required|date', 'venue' => 'nullable|string|max:160']);

        return $this->run('conference.schedule', $period, fn () => $this->conferences->schedule($conference, $request->user(), $d['scheduled_at'], $d['venue'] ?? null));
    }

    public function record(Request $request, Period $period, Conference $conference): JsonResponse
    {
        abort_unless($conference->period_id === $period->id, 404);
        $d = $request->validate(['notes' => 'nullable|string|max:5000', 'held_at' => 'nullable|date']);

        return $this->run('conference.record', $period, fn () => $this->conferences->record($conference, $request->user(), $d['notes'] ?? null, $d['held_at'] ?? null));
    }

    public function cancel(Period $period, Conference $conference): JsonResponse
    {
        abort_unless($conference->period_id === $period->id, 404);

        return $this->run('conference.cancel', $period, fn () => $this->conferences->cancel($conference));
    }

    public function approve(Request $request, Period $period, ImprovementPlan $plan): JsonResponse
    {
        abort_unless($plan->period_id === $period->id, 404);

        return $this->run('plan.approve', $period, fn () => $this->plans->approve($plan, $request->user()));
    }

    public function returnPlan(Request $request, Period $period, ImprovementPlan $plan): JsonResponse
    {
        abort_unless($plan->period_id === $period->id, 404);
        $note = $request->validate(['note' => 'required|string|max:2000'])['note'];

        return $this->run('plan.return', $period, fn () => $this->plans->returnToDraft($plan, $request->user(), $note));
    }

    /** Read-only register of filed R-13-CID-206 packets (HR's entry point; CID reads it too). */
    public function filed()
    {
        $filings = Filing::with(['period:id,name', 'filer:id,name'])
            ->orderByDesc('filed_at')
            ->get()
            ->map(fn (Filing $f) => [
                'period_id' => $f->period_id,
                'period' => $f->period?->name,
                'file_code' => $f->file_code,
                'version' => $f->version,
                'filed_at' => $f->filed_at?->toIso8601String(),
                'filed_by' => $f->filer?->name,
                'incomplete_count' => $f->incomplete_count,
                'has_scan' => $f->scan_s3_key !== null,
            ]);

        return Inertia::render('CID/TeacherEvaluation/FiledRecords', ['filings' => $filings]);
    }

    public function filing(Period $period): JsonResponse
    {
        return response()->json([
            'checklist' => $this->filing->checklist($period),
            'filing' => $this->filingPayload(Filing::where('period_id', $period->id)->first()),
        ]);
    }

    public function file(Request $request, Period $period): JsonResponse
    {
        return $this->run('filing.file', $period, fn () => [
            'filing' => $this->filingPayload($this->filing->file($period, $request->user(), $request->boolean('force'))),
        ]);
    }

    public function scan(Request $request, Period $period): JsonResponse
    {
        $data = $request->validate(['file' => 'required|string']);

        return $this->run('filing.scan', $period, function () use ($request, $period, $data) {
            $filing = Filing::where('period_id', $period->id)->first();
            if (! $filing) {
                throw new \DomainException('File the records before uploading the signed copy.');
            }

            return ['filing' => $this->filingPayload($this->filing->uploadScan($filing, $data['file'], $request->user()))];
        });
    }

    public function packet(Period $period): Response
    {
        $filing = Filing::where('period_id', $period->id)->first();
        abort_unless($filing && $filing->packet_s3_key, 404);
        AuditLogger::log(['action' => 'teacher_eval.filing.packet_view', 'auditable_type' => Filing::class, 'auditable_id' => $filing->id]);

        return response($this->filing->packetBytes($filing), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filing->file_code}-v{$filing->version}.pdf\"",
        ]);
    }

    public function scanDownload(Period $period): Response
    {
        $filing = Filing::where('period_id', $period->id)->first();
        abort_unless($filing && $filing->scan_s3_key, 404);
        $type = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($filing->scan_s3_key, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
        AuditLogger::log(['action' => 'teacher_eval.filing.scan_view', 'auditable_type' => Filing::class, 'auditable_id' => $filing->id]);

        return response($this->filing->scanBytes($filing), 200, ['Content-Type' => $type, 'Content-Disposition' => 'inline']);
    }

    private function filingPayload(?Filing $f): ?array
    {
        return $f ? [
            'id' => $f->id, 'file_code' => $f->file_code, 'version' => $f->version, 'filed_at' => $f->filed_at?->toIso8601String(),
            'incomplete_count' => $f->incomplete_count, 'hr_recipient_count' => $f->hr_recipient_count,
            'hr_notified_at' => $f->hr_notified_at?->toIso8601String(), 'has_scan' => $f->scan_s3_key !== null,
        ] : null;
    }

    /** @param callable(): mixed $fn */
    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $out = $fn();
        } catch (PlanForbiddenException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (IncompleteFilingException $e) {
            return response()->json(['message' => $e->getMessage(), 'incomplete' => $e->incomplete, 'unreleased' => $e->unreleased], 422);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.{$action}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response()->json(['ok' => true] + (is_array($out) ? $out : []));
    }
}
