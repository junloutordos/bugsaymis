<?php

namespace App\Http\Controllers;

use App\Models\Correspondence\Correspondence;
use App\Models\Correspondence\CorrespondenceRecipient;
use App\Models\User;
use App\Services\Correspondence\CorrespondenceService;
use App\Services\Discipline\StudentResolver;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * SWR-2026-0030 — outgoing correspondences to parents/guardians.
 * Employees file a signed letter; RMU reviews and releases; parents open it via a secure link.
 */
class CorrespondenceController extends Controller
{
    public function __construct(
        private CorrespondenceService $svc,
        private StudentResolver $students,
    ) {}

    // ── Access helpers ────────────────────────────────────────────────────────

    private function isRmu(Request $request): bool
    {
        return $request->user()->hasPermission('rmu.correspondences.send');
    }

    private function canViewAll(Request $request): bool
    {
        return $request->user()->hasAnyPermission(['rmu.correspondences.view', 'rmu.correspondences.send']);
    }

    private function authorizeAccess(Request $request, Correspondence $c): void
    {
        abort_unless($c->requested_by === $request->user()->id || $this->canViewAll($request), 403);
    }

    private function authorizeRequester(Request $request, Correspondence $c): void
    {
        abort_unless($c->requested_by === $request->user()->id, 403);
    }

    /** @param array<int,int> $ids */
    private function studentNames(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return DB::table('students')->whereIn('id', array_unique($ids))
            ->get(['id', 'lastname', 'firstname', 'middlename', 'pisaysystemID'])
            ->mapWithKeys(fn ($s) => [$s->id => [
                'name'  => mb_strtoupper(trim("{$s->lastname}, {$s->firstname}" . ($s->middlename ? " {$s->middlename}" : ''))),
                'pisay' => $s->pisaysystemID ?: null,
            ]])->all();
    }

    // ── List ──────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $viewAll = $this->canViewAll($request);

        $query = Correspondence::with(['requester:id,name', 'recipients'])->orderByDesc('created_at');

        if (! $viewAll) {
            $query->where('requested_by', $request->user()->id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $s = $request->input('search');
            $query->where(function ($q) use ($s) {
                $q->where('reference_no', 'like', "%{$s}%")
                  ->orWhere('subject', 'like', "%{$s}%")
                  ->orWhereIn('student_id', DB::table('students')->where(fn ($w) => $w
                      ->where('lastname', 'like', "%{$s}%")->orWhere('firstname', 'like', "%{$s}%")
                      ->orWhere('pisaysystemID', 'like', "%{$s}%"))->pluck('id'));
            });
        }

        $page  = $query->paginate(PerPage::resolve(15))->withQueryString();
        $names = $this->studentNames($page->getCollection()->pluck('student_id')->all());

        $page->getCollection()->transform(fn (Correspondence $c) => [
            'id'              => $c->id,
            'reference_no'    => $c->reference_no,
            'type'            => $c->type,
            'subject'         => $c->subject,
            'status'          => $c->status,
            'tracking_status' => $c->trackingStatus(),
            'student'         => $names[$c->student_id] ?? null,
            'requester'       => $c->requester?->name,
            'created_at'      => $c->created_at,
            'released_at'     => $c->released_at,
            'recipient_count' => $c->recipients->count(),
        ]);

        return Inertia::render('Correspondence/Index', [
            'correspondences' => $page,
            'filters'         => $request->only(['search', 'status']),
            'canViewAll'      => $viewAll,
            'canCreate'       => $request->user()->hasPermission('rmu.correspondences.create'),
        ]);
    }

    // ── Filing ────────────────────────────────────────────────────────────────

    public function create()
    {
        return Inertia::render('Correspondence/Create', ['correspondence' => null]);
    }

    private function rules(bool $fileRequired): array
    {
        return [
            'student_id'  => ['required', 'integer', 'exists:students,id'],
            'type'        => ['required', 'in:' . implode(',', Correspondence::TYPES)],
            'subject'     => ['required', 'string', 'max:255'],
            'remarks'     => ['nullable', 'string', 'max:2000'],
            'file_base64' => [$fileRequired ? 'required' : 'nullable', 'string'],
            'file_name'   => [$fileRequired ? 'required' : 'nullable', 'string', 'max:255'],
        ];
    }

    public function store(Request $request)
    {
        $v = $request->validate($this->rules(true));

        $c = $this->svc->file($request->user(), $v, $v['file_base64'], $v['file_name'], $request->ip());

        return redirect()->route('correspondences.show', $c->id)
            ->with('success', "Letter submitted to RMU as {$c->reference_no}.");
    }

    public function edit(Request $request, Correspondence $correspondence)
    {
        $this->authorizeRequester($request, $correspondence);
        abort_unless(in_array($correspondence->status, ['pending', 'returned'], true), 403);

        $student = $this->studentNames([$correspondence->student_id])[$correspondence->student_id] ?? null;

        return Inertia::render('Correspondence/Create', [
            'correspondence' => [
                'id'           => $correspondence->id,
                'reference_no' => $correspondence->reference_no,
                'student_id'   => $correspondence->student_id,
                'student_name' => $student['name'] ?? null,
                'type'         => $correspondence->type,
                'subject'      => $correspondence->subject,
                'remarks'      => $correspondence->remarks,
                'file_name'    => $correspondence->file_name,
                'return_reason' => $correspondence->status === 'returned' ? $correspondence->return_reason : null,
            ],
        ]);
    }

    public function update(Request $request, Correspondence $correspondence)
    {
        $this->authorizeRequester($request, $correspondence);
        $v = $request->validate($this->rules(false));

        $this->svc->update($correspondence, $request->user(), $v, $v['file_base64'] ?? null, $v['file_name'] ?? null, $request->ip());

        return redirect()->route('correspondences.show', $correspondence->id)->with('success', 'Request updated.');
    }

    public function withdraw(Request $request, Correspondence $correspondence)
    {
        $this->authorizeRequester($request, $correspondence);
        $this->svc->withdraw($correspondence, $request->user(), $request->ip());

        return redirect()->route('correspondences.index')->with('success', 'Request withdrawn.');
    }

    // ── Detail / review ───────────────────────────────────────────────────────

    public function show(Request $request, Correspondence $correspondence)
    {
        $this->authorizeAccess($request, $correspondence);

        $correspondence->load(['requester:id,name', 'releaser:id,name', 'recipients']);
        $isRmu   = $this->isRmu($request);
        $student = $this->studentNames([$correspondence->student_id])[$correspondence->student_id] ?? null;

        $events = $correspondence->events()->get();
        $actors = User::whereIn('id', $events->pluck('actor_id')->filter()->unique())->pluck('name', 'id');

        $reviewing = $isRmu && $correspondence->status === 'pending';

        return Inertia::render('Correspondence/Show', [
            'correspondence' => [
                'id'              => $correspondence->id,
                'reference_no'    => $correspondence->reference_no,
                'type'            => $correspondence->type,
                'subject'         => $correspondence->subject,
                'remarks'         => $correspondence->remarks,
                'status'          => $correspondence->status,
                'tracking_status' => $correspondence->trackingStatus(),
                'file_name'       => $correspondence->file_name,
                'return_reason'   => $correspondence->return_reason,
                'created_at'      => $correspondence->created_at,
                'released_at'     => $correspondence->released_at,
                'requester'       => $correspondence->requester?->name,
                'released_by'     => $correspondence->releaser?->name,
                'student'         => $student,
            ],
            'recipients' => $correspondence->recipients->map(fn ($r) => [
                'id'               => $r->id,
                'relationship'     => $r->relationship,
                'email'            => CorrespondenceRecipient::maskEmail($r->email),
                'email_source'     => $r->email_source,
                'email_status'     => $r->email_status,
                'email_error'      => $isRmu ? $r->email_error : null,
                'emailed_at'       => $r->emailed_at,
                'first_accessed_at' => $r->first_accessed_at,
                'access_count'     => $r->access_count,
                'acknowledged_at'  => $r->acknowledged_at,
                'expires_at'       => $r->expires_at,
                'locked'           => (bool) $r->locked_at,
                'revoked'          => (bool) $r->revoked_at,
            ])->values(),
            'events' => $events->map(fn ($e) => [
                'id'         => $e->id,
                'event'      => $e->event,
                'actor'      => $e->actor_id ? ($actors[$e->actor_id] ?? 'User #' . $e->actor_id) : null,
                'meta'       => $e->meta,
                'created_at' => $e->created_at,
            ])->values(),
            'candidates'  => $reviewing ? $this->svc->candidates($correspondence->student_id) : [],
            'birthdayOk'  => $reviewing ? (bool) $this->svc->studentBirthday($correspondence->student_id) : true,
            'isRmu'       => $isRmu,
            'isRequester' => $correspondence->requested_by === $request->user()->id,
        ]);
    }

    /** The signed PDF, for the requester and RMU only (private S3, streamed). */
    public function file(Request $request, Correspondence $correspondence)
    {
        $this->authorizeAccess($request, $correspondence);
        abort_unless(Storage::disk('s3')->exists($correspondence->file_path), 404);

        return response(Storage::disk('s3')->get($correspondence->file_path), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $correspondence->file_name . '"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    // ── RMU actions ───────────────────────────────────────────────────────────

    public function returnToRequester(Request $request, Correspondence $correspondence)
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $this->svc->returnToRequester($correspondence, $request->user(), $v['reason'], $request->ip());

        return redirect()->route('correspondences.show', $correspondence->id)->with('success', 'Returned to the requester.');
    }

    public function release(Request $request, Correspondence $correspondence)
    {
        $v = $request->validate([
            'recipients'                      => ['required', 'array', 'min:1', 'max:2'],
            'recipients.*.relationship'       => ['required', 'in:mother,father'],
            'recipients.*.email'              => ['nullable', 'string', 'max:255'],
            'recipients.*.email_confirmation' => ['nullable', 'string', 'max:255'],
            'recipients.*.send'               => ['boolean'],
            'recipients.*.update_record'      => ['boolean'],
        ]);

        $this->svc->release($correspondence, $request->user(), $v['recipients'], $request->ip());

        return redirect()->route('correspondences.show', $correspondence->id)
            ->with('success', 'Released. The parent/guardian notice is being sent.');
    }

    public function resend(Request $request, Correspondence $correspondence, CorrespondenceRecipient $recipient)
    {
        abort_unless($recipient->correspondence_id === $correspondence->id, 404);
        $this->svc->resend($recipient, $request->user(), $request->ip());

        return back()->with('success', 'A fresh link is being emailed.');
    }

    public function revoke(Request $request, Correspondence $correspondence, CorrespondenceRecipient $recipient)
    {
        abort_unless($recipient->correspondence_id === $correspondence->id, 404);
        $this->svc->revoke($recipient, $request->user(), $request->ip());

        return back()->with('success', 'Link revoked.');
    }

    public function searchStudents(Request $request)
    {
        return response()->json([
            'students' => $this->students->search((string) $request->query('q', ''), (int) $request->query('limit', 10)),
        ]);
    }
}
