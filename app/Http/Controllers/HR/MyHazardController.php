<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\HazardEmployeeStatement;
use App\Models\HR\HazardStatementMessage;
use App\Services\HR\HazardAccess;
use App\Services\HR\HazardStatementService;
use App\Services\Impersonation\ImpersonationService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/** The employee's own Hazard Pay statements. Every action is scoped to the signed-in owner. */
class MyHazardController extends Controller
{
    public function __construct(private HazardStatementService $statements) {}

    public function index()
    {
        $latest = $this->mine()->first();

        if ($latest) {
            return redirect()->route('my-hazard.show', $latest);
        }

        return Inertia::render('Hazard/MyStatement', ['statement' => null, 'messages' => [], 'history' => []]);
    }

    public function show(Request $request, HazardEmployeeStatement $statement)
    {
        $this->own($statement);

        $this->statements->markViewed($statement, Auth::user(), app(ImpersonationService::class)->isImpersonatingEmployee($request));
        $statement->load('review', 'messages.author:id,name');
        $snap = $statement->snapshot;

        return Inertia::render('Hazard/MyStatement', [
            'statement' => [
                'id'          => $statement->id,
                'status'      => $statement->status,
                'revision'    => $statement->revision,
                'period_from' => $snap['period_from'],
                'period_to'   => $snap['period_to'],
                'basis'       => $snap['basis'] ?? 'actual',
                'cut_off'     => $snap['cut_off'] ?? null,
                'deadline'    => $statement->review->feedback_deadline?->toDateString(),
                'window_open' => $this->statements->windowOpen($statement->review),
                'row'         => [
                    'name'               => $snap['name'],
                    'position'           => $snap['position'] ?? null,
                    'risk_level'         => $snap['risk_level'] ?? null,
                    'working_days'       => $snap['working_days'],
                    'exposure_days'      => (float) ($snap['low_days'] ?? $snap['high_days'] ?? 0),
                    'days_not_in_campus' => $snap['days_not_in_campus'],
                    'rate'               => $snap['rate'],
                    'gatepass_days'      => $snap['gatepass_days'] ?? 0,
                    'incomplete_days'    => $snap['incomplete_days'] ?? 0,
                    'remarks'            => $snap['remarks'] ?? null,
                    'note'               => $snap['note'] ?? null,
                    'daily'              => $snap['daily'] ?? [],
                ],
            ],
            'messages' => $statement->messages->map(fn (HazardStatementMessage $m) => [
                'id'           => $m->id,
                'revision'     => $m->revision,
                'kind'         => $m->kind,
                'body'         => $m->body,
                'days'         => $m->days,
                'decision'     => $m->decision,
                'has_evidence' => $m->evidence_key !== null,
                'author'       => $m->author?->name,
                'mine'         => $m->author_id === Auth::id(),
                'at'           => $m->created_at?->toIso8601String(),
            ])->values(),
            'history' => $this->mine()->get()->map(fn (HazardEmployeeStatement $s) => [
                'id' => $s->id, 'status' => $s->status,
                'period_from' => $s->snapshot['period_from'], 'period_to' => $s->snapshot['period_to'],
                'basis' => $s->snapshot['basis'] ?? 'actual',
            ])->values(),
        ]);
    }

    public function confirm(Request $request, HazardEmployeeStatement $statement)
    {
        $this->own($statement);

        return $this->respond($request, fn () => $this->statements->confirm($statement, Auth::user()), 'Thanks — your statement is confirmed.');
    }

    public function concern(Request $request, HazardEmployeeStatement $statement)
    {
        $this->own($statement);
        $data = $request->validate([
            'body'            => 'required|string|max:2000',
            'days'            => 'required|array|min:1|max:31',
            'days.*'          => 'string',
            'evidence_base64' => 'nullable|string|max:7500000',
        ]);

        return $this->respond($request, fn () => $this->statements->raiseConcern(
            $statement, Auth::user(), $data['body'], $data['days'], $data['evidence_base64'] ?? null
        ), 'Your concern was sent to HR.');
    }

    public function reply(Request $request, HazardEmployeeStatement $statement)
    {
        $this->own($statement);
        $data = $request->validate(['body' => 'required|string|max:2000']);

        return $this->respond($request, fn () => $this->statements->reply($statement, Auth::user(), $data['body']), 'Message sent.');
    }

    /** Private S3 evidence, only to the owner or someone with Hazard Pay access. */
    public function evidence(HazardEmployeeStatement $statement, HazardStatementMessage $message)
    {
        abort_unless($message->statement_id === $statement->id && $message->evidence_key, 404);
        $user = Auth::user();
        abort_unless($statement->user_id === $user->id || app(HazardAccess::class)->canView($user), 404);

        // Type comes from our own stored extension, never from the upload; sandboxed, and only raster images render inline.
        $ext  = strtolower(pathinfo($message->evidence_key, PATHINFO_EXTENSION));
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'][$ext] ?? null;
        abort_unless($mime, 404);

        return Storage::disk('s3')->response($message->evidence_key, 'evidence.'.$ext, [
            'Content-Type'            => $mime,
            'Content-Disposition'     => ($ext === 'pdf' ? 'attachment' : 'inline').'; filename="evidence.'.$ext.'"',
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }

    private function own(HazardEmployeeStatement $statement): void
    {
        abort_unless($statement->user_id === Auth::id(), 404);
    }

    private function mine()
    {
        return HazardEmployeeStatement::where('user_id', Auth::id())->orderByDesc('review_id');
    }

    private function respond(Request $request, \Closure $action, string $success)
    {
        try {
            $action();
        } catch (DomainException $e) {
            return $request->wantsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->withErrors(['_error' => $e->getMessage()]);
        }

        return $request->wantsJson() ? response()->json(['ok' => true, 'message' => $success]) : back()->with('success', $success);
    }
}
