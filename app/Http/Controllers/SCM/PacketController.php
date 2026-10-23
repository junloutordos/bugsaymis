<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\NotificationService;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmCompleteness;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmDocuments;
use App\Services\SCM\ScmDocumentTables;
use App\Services\SCM\ScmOverrideService;
use App\Services\SCM\ScmPacketService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PacketController extends Controller
{
    public function __construct(
        private ScmAccess $access,
        private ScmPacketService $packets,
        private ScmOverrideService $overrides,
    ) {
    }

    public function store(Request $request, ScmDataCollector $collector)
    {
        $data = $request->validate([
            'section_id' => ['required', 'integer', 'exists:sections,id'],
            'school_year_id' => ['required', 'integer', 'exists:school_years,id'],
            'quarter' => ['required', 'integer', 'between:1,4'],
        ]);
        $user = $request->user();
        abort_unless(
            $this->access->canEditSection($user, $data['section_id'], $data['school_year_id']) || $this->access->canCheck($user, $data['section_id'], $data['school_year_id']),
            403,
        );

        try {
            $collector->collect(new ScmPacket($data));          // dry run: surfaces a missing subject group / quarter dates before saving
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['packet' => $e->getMessage()]);
        }

        $packet = $this->packets->generate($data['section_id'], $data['school_year_id'], $data['quarter']);

        return redirect()->route('scm.packets.show', $packet);
    }

    public function show(Request $request, ScmPacket $packet)
    {
        $user = $request->user();
        abort_unless($this->access->canViewSection($user, $packet->section_id, $packet->school_year_id), 403);

        $abilities = $this->abilities($user, $packet);
        $blocked = null;
        $viewModel = null;
        try {
            $viewModel = $this->packets->viewModel($packet);
        } catch (DomainException $e) {
            $blocked = $e->getMessage();
        }

        if ($viewModel && ! $this->can($user, 'scm.guidance.context')) {
            $viewModel['context'] = array_map(fn ($c) => ['guidance' => []] + $c, $viewModel['context']);
        }

        return Inertia::render('SCM/Packet/Show', [
            'packet' => $packet->only(['id', 'status', 'section_id', 'quarter', 'school_year_id', 'snapshot_at', 'submitted_at', 'checked_at', 'locked_at', 'released_at']),
            'viewModel' => $viewModel,
            'blocked' => $blocked,
            'abilities' => $abilities,
            'adjustmentsPanel' => ($viewModel && $abilities['override']) ? $this->overrides->panel($packet) : null,
            'docOrder' => $viewModel ? array_values(array_filter([...ScmDocuments::ORDER, ScmDocuments::FORM], fn ($k) => isset($viewModel['documents'][$k]))) : [],
            'docTitles' => ScmDocuments::TITLES,
            'tables' => $viewModel ? ScmDocumentTables::forViewModel($viewModel) : [],
        ]);
    }

    public function submit(Request $request, ScmPacket $packet)
    {
        abort_unless($this->abilities($request->user(), $packet)['submit'], 403);

        $missing = ScmCompleteness::for($this->packets->buildLive($packet));
        if ($missing['items'] !== [] && ! $request->boolean('acknowledge_incomplete')) {
            return response()->json([
                'message' => 'This packet is missing '.count($missing['items']).' item(s). Complete them, or submit anyway.',
                'missing' => $missing['items'],
            ], 422);
        }

        $this->packets->submit($packet, $request->user()->id);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Packet submitted. Its numbers are now frozen.');
    }

    public function unlock(Request $request, ScmPacket $packet)
    {
        abort_unless($this->can($request->user(), 'scm.packet.unlock'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->packets->unlock($packet, $request->user()->id, $data['reason']);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Packet unlocked and returned to draft.');
    }

    public function release(Request $request, ScmPacket $packet)
    {
        abort_unless($this->abilities($request->user(), $packet)['release'], 403);
        $this->packets->release($packet, $request->user()->id);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Grades released. Students and parents are being notified.');
    }

    public function retract(Request $request, ScmPacket $packet)
    {
        abort_unless($this->abilities($request->user(), $packet)['retract'], 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->packets->retract($packet, $request->user()->id, $data['reason']);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Release retracted. Students no longer see these grades.');
    }

    /** Release every locked, not-yet-released packet of a quarter (optionally one grade level) that the user may release. */
    public function releaseBulk(Request $request)
    {
        $data = $request->validate([
            'school_year_id' => ['required', 'integer', 'exists:school_years,id'],
            'quarter' => ['required', 'integer', 'between:1,4'],
            'level' => ['nullable', 'integer', 'between:7,12'],
        ]);

        $packets = ScmPacket::with('section')->where('school_year_id', $data['school_year_id'])
            ->where('quarter', $data['quarter'])->where('status', 'locked')->whereNull('released_at')
            ->when($data['level'] ?? null, fn ($q, $level) => $q->whereHas('section', fn ($s) => $s->where('levelid', $level)))
            ->get();

        $released = 0;
        foreach ($packets as $packet) {
            if ($this->access->canRelease($request->user(), $packet->section_id, $packet->school_year_id)) {
                $this->packets->release($packet, $request->user()->id);
                $released++;
            }
        }

        return back()->with($released ? 'success' : 'error', $released ? "{$released} packet(s) released. Students and parents are being notified." : 'No locked packets were available for you to release.');
    }

    public function returnToDraft(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canCheck($request->user(), $packet->section_id, $packet->school_year_id), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->packets->returnToDraft($packet, $request->user()->id, $data['reason']);

        $this->notifyAdviser($packet, $data['reason']);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Packet returned to the adviser.');
    }

    public function completeness(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canViewSection($request->user(), $packet->section_id, $packet->school_year_id), 403);
        $c = ScmCompleteness::for($this->packets->viewModel($packet));

        return response()->json(['narratives' => $c['narratives'], 'ratings' => $c['ratings'], 'grades' => $c['grades']]);
    }

    private function notifyAdviser(ScmPacket $packet, string $reason): void
    {
        try {
            $term = app(RosterService::class)->currentAcademicTerm($packet->schoolYear);
            $adviserId = app(AdvisoryScheduleScopeService::class)->adviserUserIdsBySection($term->id, [$packet->section_id])->get($packet->section_id);
            $adviser = $adviserId ? User::find($adviserId) : null;
            $adviser && NotificationService::notifyUser(
                $adviser, 'SCM Packet', "SCM-{$packet->id}", 'Returned for revision',
                route('scm.packets.show', $packet), $reason,
            );
        } catch (\Throwable) {
            // a failed notification must never undo the workflow step
        }
    }

    public function check(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canCheck($request->user(), $packet->section_id, $packet->school_year_id), 403);
        $this->packets->check($packet, $request->user()->id);

        return back()->with('success', 'Packet checked.');
    }

    public function lock(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canLock($request->user(), $packet->section_id, $packet->school_year_id), 403);
        $this->packets->lock($packet, $request->user()->id);

        return back()->with('success', 'Packet locked.');
    }

    private function can(User $user, string $permission): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission($permission);
    }

    /** @return array{edit:bool,submit:bool,check:bool,lock:bool,release:bool,retract:bool,unlock:bool,return:bool,settings:bool,override:bool} */
    private function abilities(User $user, ScmPacket $packet): array
    {
        $draft = $packet->status === 'draft';
        $own = $this->access->canEditSection($user, $packet->section_id, $packet->school_year_id);

        return [
            'edit' => $draft && $own,
            'submit' => $draft && $own && $this->can($user, 'scm.packet.submit'),
            'check' => $packet->status === 'submitted' && $this->access->canCheck($user, $packet->section_id, $packet->school_year_id),
            'lock' => $packet->status === 'checked' && $this->access->canLock($user, $packet->section_id, $packet->school_year_id),
            'release' => $packet->status === 'locked' && ! $packet->isReleased() && $this->access->canRelease($user, $packet->section_id, $packet->school_year_id),
            'retract' => $packet->isReleased() && $this->access->canRelease($user, $packet->section_id, $packet->school_year_id),
            'unlock' => $packet->status === 'locked' && $this->can($user, 'scm.packet.unlock'),
            'return' => in_array($packet->status, ['submitted', 'checked'], true) && $this->access->canCheck($user, $packet->section_id, $packet->school_year_id),
            'settings' => $this->can($user, 'scm.config.manage'),
            'override' => $draft && $this->access->canOverrideSection($user, $packet->section_id, $packet->school_year_id),
        ];
    }
}
