<?php

namespace App\Http\Controllers\IHeat;

use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Services\IHeat\AssessmentPresenter;
use App\Services\IHeat\EvidenceStore;
use App\Services\IHeat\IHeatAccess;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/** The employee's own iHEAT self-assessment. Every action is scoped to the signed-in user — there is no assessment id to tamper with. */
class MyAssessmentController extends IHeatController
{
    public function __construct(
        private IHeatWorkflowService $flow,
        private AssessmentPresenter $presenter,
        private IHeatAccess $access,
    ) {}

    public function index()
    {
        $user = Auth::user();
        if (! $this->access->canSelfAssess($user)) {
            // Reviewers and HR who are not on the roster land on the first tab they can use.
            if ($this->access->canReview($user)) {
                return redirect()->route('iheat.review.index');
            }
            abort_unless($this->access->canManage($user), 403, 'iHEAT self-assessment is for Plantilla employees.');

            return redirect()->route('iheat.admin.index');
        }

        $cycle      = $this->cycle();
        $assessment = $cycle ? Assessment::with('cycle.rubric')->where('cycle_id', $cycle->id)->where('user_id', $user->id)->first() : null;

        return Inertia::render('IHeat/MyAssessment', [
            'abilities'  => $this->abilities(),
            'cycle'      => $cycle ? [
                'id' => $cycle->id, 'name' => $cycle->name, 'open' => $cycle->isOpen(),
                'opens_on' => $cycle->opens_on->toDateString(), 'closes_on' => $cycle->closes_on->toDateString(),
            ] : null,
            'assessment' => $assessment ? $this->presenter->forEmployee($assessment) : null,
            'rubric'     => $cycle ? ($assessment?->rubric_snapshot ?? $cycle->rubric->data) : null,
            'prefill'    => ['name' => $user->name, 'position' => $user->position, 'category' => $user->emp_category, 'office' => $user->officeName()],
            'history'    => Assessment::with('cycle')->where('user_id', $user->id)->when($cycle, fn ($q) => $q->where('cycle_id', '<>', $cycle->id))
                ->latest('id')->get()->map(fn (Assessment $h) => [
                    'id' => $h->id, 'cycle' => $h->cycle->name, 'status' => $h->status,
                    'final_index' => $h->status === Assessment::APPROVED ? $h->final_index : null,
                    'category'    => $h->status === Assessment::APPROVED ? $h->category : null,
                ])->values(),
        ]);
    }

    public function start(Request $request)
    {
        return $this->respond($request, function () {
            $cycle = Cycle::current();
            if (! $cycle) {
                throw new \DomainException('No assessment cycle is open right now.');
            }
            $this->flow->startOrGet(Auth::user(), $cycle);
        }, 'Your assessment is ready. Your answers save automatically.');
    }

    public function draft(Request $request)
    {
        $data = $request->validate([
            'answers'     => 'required|array',
            'workstation' => 'nullable|string|max:190',
        ]);

        return $this->respond($request, fn () => $this->flow->saveDraft($this->mine(), Auth::user(), $data['answers'], $data['workstation'] ?? null), 'Saved.');
    }

    /** Corrects a submitted assessment before the committee starts reviewing it. */
    public function revise(Request $request)
    {
        $data = $request->validate([
            'answers'     => 'required|array',
            'workstation' => 'required|string|max:190',
            'feedback'    => 'nullable|string|max:2000',
            'pin'         => 'nullable|string|max:64',
        ]);

        return $this->respond($request, fn () => $this->flow->revise($this->mine(), Auth::user(), $data['answers'], $data['workstation'], $data['feedback'] ?? null, $data['pin'] ?? null),
            'Your changes were saved. The committee will review the updated answers.');
    }

    public function submit(Request $request)
    {
        $data = $request->validate(['consent' => 'required|boolean', 'feedback' => 'nullable|string|max:2000', 'pin' => 'nullable|string|max:64']);

        return $this->respond($request, fn () => $this->flow->submit($this->mine(), Auth::user(), (bool) $data['consent'], $data['feedback'] ?? null, $data['pin'] ?? null),
            'Submitted. The committee will review it, and you can follow its status on this page.');
    }

    public function restart(Request $request)
    {
        return $this->respond($request, fn () => $this->flow->restart($this->mine(), Auth::user()), 'You can edit and submit again.');
    }

    public function storeEvidence(Request $request)
    {
        $data = $request->validate(['evidence_base64' => 'required|string|max:7500000']);

        return $this->respond($request, fn () => $this->flow->attachEvidence($this->mine(), Auth::user(), $data['evidence_base64']), 'File attached.');
    }

    /** Private S3 file: the owner, committee reviewers and iHEAT managers only. */
    public function evidence(Assessment $assessment, EvidenceStore $store)
    {
        $user = Auth::user();
        abort_unless($assessment->evidence_key, 404);
        abort_unless(
            $assessment->user_id === $user->id || $this->access->canReview($user) || $this->access->canManage($user),
            404
        );
        $mime = $store->mimeFor($assessment->evidence_key);
        abort_unless($mime, 404);
        $ext = strtolower(pathinfo($assessment->evidence_key, PATHINFO_EXTENSION));

        return Storage::disk('s3')->response($assessment->evidence_key, 'evidence.'.$ext, [
            'Content-Type'            => $mime,
            'Content-Disposition'     => ($ext === 'pdf' ? 'attachment' : 'inline').'; filename="evidence.'.$ext.'"',
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }

    /** The open cycle, or the most recent one so a closed cycle still shows (and refuses) clearly. */
    private function cycle(): ?Cycle
    {
        return Cycle::current() ?? Cycle::orderByDesc('opens_on')->orderByDesc('id')->first();
    }

    private function mine(): Assessment
    {
        $cycle = $this->cycle();
        $a     = $cycle ? Assessment::where('cycle_id', $cycle->id)->where('user_id', Auth::id())->first() : null;
        if (! $a) {
            throw new \DomainException('Start your assessment first.');
        }

        return $a;
    }
}
