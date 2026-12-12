<?php

namespace App\Http\Controllers\ALP;

use App\Exports\AlpConsolidatedReportExport;
use App\Http\Controllers\Controller;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Seaap\Period;
use App\Models\Seaap\Release;
use App\Models\Seaap\Response;
use App\Models\Seaap\Task;
use App\Services\ALP\AlpPdfService;
use App\Services\ALP\AlpRosterService;
use App\Services\Seaap\PeriodService;
use App\Services\Seaap\ResultService;
use App\Services\Seaap\SeaapAccess;
use App\Mail\SeaapReminderMail;
use App\Models\Student;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/** SWR-2026-0078: the ALP Coordinator's side of the adviser evaluation, and each adviser's released result. */
class SeaapController extends Controller
{
    public function __construct(private SeaapAccess $access, private PeriodService $periods, private ResultService $results) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $all = $this->access->canViewAll($user);
        abort_unless($all || AlpProgramCycle::where('adviser_id', $user->id)->exists()
            || Release::where('adviser_id', $user->id)->exists(), 403);

        return Inertia::render('CID/ALP/Seaap/Index', [
            'canManage' => $this->access->canManage($user),
            'canViewAll' => $all,
            'periods' => $all ? Period::with(['schoolYear:id,name', 'term:id,name'])
                ->withCount(['tasks', 'responses', 'releases'])->latest('id')->get()
                ->map(fn (Period $p) => $this->periodProps($p) + [
                    'eligible' => $p->tasks_count, 'respondents' => $p->responses_count, 'released' => $p->releases_count,
                ])->all() : [],
            'terms' => $this->access->canManage($user) ? AcademicTerm::with('schoolYear:id,name,is_current')
                ->whereIn('school_year_id', SchoolYear::where('is_current', true)->pluck('id'))
                ->whereNotIn('id', Period::pluck('academic_term_id'))->orderBy('start_date')->get()
                ->map(fn (AcademicTerm $t) => ['id' => $t->id, 'label' => "{$t->name}, S.Y. {$t->schoolYear?->name}"])->all() : [],
            'mine' => Release::where('adviser_id', $user->id)->with(['period', 'cycle.program:id,name'])->latest('released_at')->get()
                ->map(function (Release $r) {
                    $result = $this->results->forUnit($r->period, $r->alp_program_cycle_id, $r->adviser_id, true);

                    return [
                        'period_id' => $r->period_id, 'cycle_id' => $r->alp_program_cycle_id, 'adviser_id' => $r->adviser_id,
                        'period' => $r->period->name, 'club' => $r->cycle?->program?->name, 'overall' => $result['overall'],
                        'respondents' => $result['respondents'], 'eligible' => $result['eligible'],
                    ];
                })->all(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'academic_term_id' => ['required', 'exists:academic_terms,id'],
            'name' => ['required', 'string', 'max:120'],
            'opens_on' => ['nullable', 'date'],
            'closes_on' => ['nullable', 'date', 'after_or_equal:opens_on'],
            'campus_only' => ['boolean'],
        ]);

        return $this->attempt(function () use ($data) {
            $period = $this->periods->create($data);

            return redirect()->route('alp.seaap.show', $period)->with('success', 'Evaluation created. Open it when students should start.');
        });
    }

    public function update(Request $request, Period $period)
    {
        $this->authorizeManage($request);
        $period->update($request->validate(['campus_only' => ['required', 'boolean']]));

        return back()->with('success', 'Setting saved.');
    }

    public function destroy(Request $request, Period $period)
    {
        $this->authorizeManage($request);
        if ($period->status !== 'draft') {
            return back()->with('error', 'Only a draft evaluation can be deleted.');
        }
        $period->delete();

        return redirect()->route('alp.seaap.index')->with('success', 'Draft evaluation deleted.');
    }

    public function show(Request $request, Period $period, AlpRosterService $roster)
    {
        abort_unless($this->access->canViewAll($request->user()), 403);
        $period->load(['schoolYear:id,name', 'term:id,name']);

        return Inertia::render('CID/ALP/Seaap/Show', [
            'canManage' => $this->access->canManage($request->user()),
            'period' => $this->periodProps($period),
            'units' => $this->results->units($period),
            'coverage' => [
                'unassigned' => $roster->unassignedGrades7To10($period->school_year_id)->count(),
                'clubs_without_adviser' => AlpProgramCycle::where('school_year_id', $period->school_year_id)->whereNull('adviser_id')
                    ->whereHas('memberships', fn ($q) => $q->where('status', 'active'))
                    ->with('program:id,name')->get()->map(fn ($c) => $c->program?->name)->filter()->values()->all(),
            ],
        ]);
    }

    public function open(Request $request, Period $period)
    {
        $this->authorizeManage($request);

        return $this->attempt(function () use ($period, $request) {
            $this->periods->open($period, $request->user());

            return back()->with('success', 'Evaluation opened. Club members can now answer in the Student Portal.');
        });
    }

    /** Nudge the students who have not answered yet (push + email). The whole evaluation or one club. */
    public function remind(Request $request, Period $period)
    {
        $this->authorizeManage($request);
        $data = $request->validate(['cycle_id' => 'nullable|integer']);
        if ($period->status !== 'open') {
            return response()->json(['message' => 'Only an open evaluation can be reminded.'], 422);
        }

        $pending = Task::where('period_id', $period->id)->where('status', '!=', 'submitted')
            ->when($data['cycle_id'] ?? null, fn ($q, $cycle) => $q->where('alp_program_cycle_id', $cycle))->get();
        if ($pending->isEmpty()) {
            return response()->json(['sent' => 0, 'message' => 'Everyone has answered.']);
        }
        if (! Cache::add('seaap-remind:'.$period->id.':'.($data['cycle_id'] ?? 'all'), now()->toIso8601String(), now()->addHours(6))) {
            return response()->json(['message' => 'A reminder was already sent recently. You can send another in a few hours.'], 429);
        }

        $push = app(StudentPushService::class);
        $closesOn = $period->closes_on?->toDateString();
        $sent = 0;
        foreach (Student::whereIn('id', $pending->pluck('student_id'))->get() as $student) {
            $sent++;
            try {
                $push->send((int) $student->id, 'Answer your ALP adviser evaluation', "The {$period->name} evaluation is still waiting for your answers.", ['type' => 'seaap_reminder']);
            } catch (\Throwable $e) {
                logger()->warning('SEAAP push reminder failed', ['student_id' => $student->id, 'error' => $e->getMessage()]);
            }
            if (($email = trim((string) $student->student_email)) !== '') {
                try {
                    Mail::to($email)->send(new SeaapReminderMail($student, $period->name, $closesOn));
                } catch (\Throwable $e) {
                    logger()->warning('SEAAP email reminder failed', ['student_id' => $student->id, 'error' => $e->getMessage()]);
                }
            }
        }

        return response()->json(['sent' => $sent]);
    }

    public function sync(Request $request, Period $period)
    {
        $this->authorizeManage($request);

        return $this->attempt(function () use ($period) {
            $r = $this->periods->sync($period);

            return back()->with('success', "Club rosters applied: {$r['created']} added, {$r['updated']} updated, {$r['removed']} removed.");
        });
    }

    public function close(Request $request, Period $period)
    {
        $this->authorizeManage($request);

        return $this->attempt(function () use ($period, $request) {
            $this->periods->close($period, $request->user());

            return back()->with('success', 'Evaluation closed. Results are ready for review.');
        });
    }

    public function reopen(Request $request, Period $period)
    {
        $this->authorizeManage($request);

        return $this->attempt(function () use ($period, $request) {
            $this->periods->reopen($period, $request->user());

            return back()->with('success', 'Evaluation reopened.');
        });
    }

    public function result(Request $request, Period $period, int $cycle, int $adviser)
    {
        $all = $this->authorizeResult($request, $period, $cycle, $adviser);

        return Inertia::render('CID/ALP/Seaap/Result', [
            'canManage' => $this->access->canManage($request->user()),
            'canViewAll' => $all,
            'period' => $this->periodProps($period->load(['schoolYear:id,name', 'term:id,name'])),
            'result' => $this->results->forUnit($period, $cycle, $adviser, ! $all),
        ]);
    }

    /** The adviser's copy (IPCR supporting document): always with the comment threshold and moderation applied. */
    public function resultPdf(Request $request, Period $period, int $cycle, int $adviser, AlpPdfService $pdf)
    {
        $this->authorizeResult($request, $period, $cycle, $adviser);
        $period->load(['schoolYear:id,name', 'term:id,name']);
        $result = $this->results->forUnit($period, $cycle, $adviser, true);

        return $this->pdfResponse($pdf->seaapResult($period, $result), "SEAAP-{$result['club']}-{$result['adviser']}");
    }

    public function summaryPdf(Request $request, Period $period, AlpPdfService $pdf)
    {
        $this->authorizeSummary($request, $period);
        $period->load(['schoolYear:id,name', 'term:id,name']);

        return $this->pdfResponse($pdf->seaapSummary($period, $this->results->summary($period)), "SEAAP-{$period->name}");
    }

    public function summaryExcel(Request $request, Period $period)
    {
        $this->authorizeSummary($request, $period);
        $period->load('schoolYear:id,name');

        return Excel::download(new AlpConsolidatedReportExport($this->results->summary($period), $period->schoolYear?->name ?? ''),
            $this->filename("SEAAP-{$period->name}").'.xlsx');
    }

    public function release(Request $request, Period $period, int $cycle, int $adviser)
    {
        $this->authorizeManage($request);

        return $this->attempt(function () use ($request, $period, $cycle, $adviser) {
            $this->results->release($period, $cycle, $adviser, $request->user());

            return back()->with('success', 'Result released to the adviser.');
        });
    }

    public function releaseAll(Request $request, Period $period)
    {
        $this->authorizeManage($request);

        return $this->attempt(function () use ($request, $period) {
            $count = $this->results->releaseAll($period, $request->user());

            return back()->with('success', $count === 1 ? '1 result released.' : "{$count} results released.");
        });
    }

    public function unrelease(Request $request, Period $period, int $cycle, int $adviser)
    {
        $this->authorizeManage($request);
        $this->results->unrelease($period, $cycle, $adviser);

        return back()->with('success', 'Result withdrawn. The adviser can no longer see it.');
    }

    public function moderate(Request $request, Period $period, Response $response)
    {
        $this->authorizeManage($request);
        abort_unless((int) $response->period_id === $period->id, 404);
        $data = $request->validate(['field' => ['required', 'in:strengths,suggestions'], 'hidden' => ['required', 'boolean']]);

        return $this->attempt(function () use ($period, $response, $data) {
            $this->results->moderate($period, $response, $data['field'], (bool) $data['hidden']);

            return back();
        });
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($this->access->canManage($request->user()), 403);
    }

    /** Scores exist only after closing; the adviser sees their own once released. Returns whether the viewer sees all. */
    private function authorizeResult(Request $request, Period $period, int $cycle, int $adviser): bool
    {
        abort_unless($period->status === 'closed', 403, 'Results are available after the evaluation closes.');
        abort_unless(Task::where('period_id', $period->id)->where('alp_program_cycle_id', $cycle)->where('adviser_id', $adviser)->exists()
            || Response::where('period_id', $period->id)->where('alp_program_cycle_id', $cycle)->where('adviser_id', $adviser)->exists(), 404);
        if ($this->access->canViewAll($request->user())) {
            return true;
        }
        abort_unless((int) $request->user()->id === $adviser && $this->results->isReleased($period, $cycle, $adviser), 403);

        return false;
    }

    private function authorizeSummary(Request $request, Period $period): void
    {
        abort_unless($this->access->canViewAll($request->user()), 403);
        abort_unless($period->status === 'closed', 403, 'The report is available after the evaluation closes.');
    }

    private function attempt(callable $action)
    {
        try {
            return $action();
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    private function periodProps(Period $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'status' => $p->status, 'campus_only' => $p->campus_only,
            'term' => $p->term?->name, 'school_year' => $p->schoolYear?->name,
            'opens_on' => $p->opens_on?->toDateString(), 'closes_on' => $p->closes_on?->toDateString(),
        ];
    }

    private function pdfResponse(string $bytes, string $name)
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($name).'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function filename(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
    }
}
