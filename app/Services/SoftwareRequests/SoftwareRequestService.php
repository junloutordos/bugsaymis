<?php

namespace App\Services\SoftwareRequests;

use App\Jobs\SoftwareRequests\TriageSoftwareRequestJob;
use App\Models\SoftwareRequest;
use App\Models\SoftwareRequestAttachment;
use App\Models\SoftwareRequestEvent;
use App\Mail\SoftwareRequestDecisionMail;
use App\Mail\SoftwareRequestManagerMail;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SoftwareRequestService
{
    public const MAX_ATTACHMENT_BYTES = 4 * 1024 * 1024;
    public const MAX_ATTACHMENTS = 6;
    // Base64 inflates by a third; nginx accepts 20 MB bodies, so keep the raw total well under that.
    public const MAX_TOTAL_BYTES = 14 * 1024 * 1024;

    private const ALLOWED_MIMES = [
        'image/png'       => 'png',
        'image/jpeg'      => 'jpg',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    /** Events a requester may see on their own timeline (AI triage stays admin-only). */
    private const REQUESTER_VISIBLE_EVENTS = ['submitted', 'comment', 'needs_info', 'approved', 'declined', 'deferred', 'agent_status', 'released', 'status_changed'];

    /**
     * @param  array<int, array{kind:string,name:string,data_uri:string}>  $attachments
     */
    public function create(User $user, array $data, array $attachments): SoftwareRequest
    {
        // Decode + verify everything first so a bad file never leaves a half-created request behind.
        $decoded = array_map(fn ($a) => $this->decodeAttachment($a['data_uri']) + ['kind' => $a['kind'], 'name' => $a['name']], $attachments);

        if (array_sum(array_map(fn ($f) => strlen($f['bytes']), $decoded)) > self::MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages(['attachments' => 'Attachments together must be 14 MB or smaller.']);
        }

        $request = DB::transaction(function () use ($user, $data) {
            return SoftwareRequest::create([
                'request_no'     => $this->generateNo(),
                'user_id'        => $user->id,
                'type'           => $data['type'],
                'title'          => $data['title'],
                'description'    => $data['description'],
                'module_key'     => $data['module_key'] ?? null,
                'justification'  => $data['justification'] ?? null,
                'urgency'        => $data['urgency'] ?? 'normal',
                'affected_roles' => $data['affected_roles'] ?? null,
            ]);
        });

        foreach ($decoded as $file) {
            $this->storeDecoded($request, $file);
        }

        $this->addEvent($request, 'submitted', null, $user->id);
        $this->notifyManagers($request, 'New request', $request->title.' — '.ucfirst($request->urgency).' urgency, from '.$user->name);

        TriageSoftwareRequestJob::dispatch($request->id)->afterCommit();

        return $request;
    }

    public function delete(SoftwareRequest $request, User $by): void
    {
        DB::transaction(function () use ($request, $by) {
            $locked = SoftwareRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, SoftwareRequest::UNDELETABLE, true)) {
                throw new \DomainException('A request that is in development or released cannot be deleted.');
            }

            $this->addEvent($locked, 'deleted', null, $by->id);
            $locked->delete();

            AuditLogger::log([
                'action'     => 'software_request.deleted',
                'new_values' => ['request_no' => $locked->request_no, 'title' => $locked->title, 'status' => $locked->status],
            ]);
        });
    }

    public function generateNo(): string
    {
        $prefix = 'SWR-' . now()->format('Y');

        $seq = SoftwareRequest::withTrashed()->where('request_no', 'like', "{$prefix}-%")
            ->lockForUpdate()
            ->select(DB::raw("MAX(CAST(SUBSTRING_INDEX(request_no, '-', -1) AS UNSIGNED)) as seq"))
            ->value('seq') ?? 0;

        return sprintf('%s-%04d', $prefix, $seq + 1);
    }

    /** @return array{mime:string,bytes:string} */
    public function decodeAttachment(string $dataUri): array
    {
        if (! preg_match('#^data:([a-z]+/[a-z+.-]+);base64,(.+)$#s', $dataUri, $m) || ! isset(self::ALLOWED_MIMES[$m[1]])) {
            throw ValidationException::withMessages(['attachments' => 'Attachments must be PNG, JPEG, WebP or PDF files.']);
        }

        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['attachments' => 'An attachment could not be read.']);
        }
        if (strlen($bytes) > self::MAX_ATTACHMENT_BYTES) {
            throw ValidationException::withMessages(['attachments' => 'Each attachment must be 4 MB or smaller.']);
        }

        $actual = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($actual !== $m[1]) {
            throw ValidationException::withMessages(['attachments' => 'An attachment does not match its declared file type.']);
        }

        return ['mime' => $m[1], 'bytes' => $bytes];
    }

    public function storeAttachment(SoftwareRequest $request, string $kind, string $name, string $dataUri): SoftwareRequestAttachment
    {
        return $this->storeDecoded($request, $this->decodeAttachment($dataUri) + ['kind' => $kind, 'name' => $name]);
    }

    private function storeDecoded(SoftwareRequest $request, array $file): SoftwareRequestAttachment
    {
        $ext = self::ALLOWED_MIMES[$file['mime']];
        $key = sprintf('software-requests/%s/%d/%s.%s', now()->format('Y/m'), $request->id, bin2hex(random_bytes(8)), $ext);
        Storage::disk('s3')->put($key, $file['bytes']);

        return $request->attachments()->create([
            'kind'          => in_array($file['kind'], ['flowchart', 'document'], true) ? $file['kind'] : 'document',
            'original_name' => mb_substr(basename($file['name']), 0, 255),
            'mime'          => $file['mime'],
            'size'          => strlen($file['bytes']),
            's3_key'        => $key,
        ]);
    }

    public function addEvent(SoftwareRequest $request, string $type, ?string $body = null, ?int $userId = null, ?array $meta = null): SoftwareRequestEvent
    {
        return $request->events()->create(['type' => $type, 'body' => $body, 'user_id' => $userId, 'meta' => $meta]);
    }

    private const DECISIONS = [
        'approve'    => ['status' => 'approved',   'event' => 'approved',   'label' => 'Approved'],
        'decline'    => ['status' => 'declined',   'event' => 'declined',   'label' => 'Declined'],
        'defer'      => ['status' => 'deferred',   'event' => 'deferred',   'label' => 'Deferred'],
        'needs_info' => ['status' => 'needs_info', 'event' => 'needs_info', 'label' => 'More information needed'],
    ];

    /**
     * Record the administrator's decision. Only a request still awaiting a decision can be decided;
     * a second call (double-click, concurrent tab) throws instead of re-notifying the requester.
     *
     * @throws \DomainException when the request has already been decided
     */
    public function decide(SoftwareRequest $request, User $admin, string $action, ?string $note, ?string $planMd): SoftwareRequest
    {
        $rule = self::DECISIONS[$action] ?? throw new \InvalidArgumentException("Unknown decision [{$action}].");
        $note = $note !== null ? trim($note) : null;

        if (in_array($action, ['decline', 'needs_info'], true) && ($note === null || $note === '')) {
            throw ValidationException::withMessages(['note' => 'A note for the requester is required.']);
        }

        DB::transaction(function () use ($request, $admin, $rule, $note, $planMd) {
            $locked = SoftwareRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, SoftwareRequest::DECIDABLE, true)) {
                throw new \DomainException('This request has already been decided.');
            }

            $locked->update([
                'status'        => $rule['status'],
                'decision_note' => $note,
                'decided_by'    => $admin->id,
                'decided_at'    => now(),
                'plan_md'       => $planMd !== null ? $planMd : $locked->plan_md,
            ]);
            $this->addEvent($locked, $rule['event'], $note, $admin->id);
        });

        $request->refresh();
        $this->forgetBadges($request);
        $this->notifyRequester($request, $rule['label'], $note);

        return $request;
    }

    /**
     * Moves an administrator may make on a request that has already been decided.
     * label = what the requester is told (null = internal move, no notification); note = a note is mandatory.
     * Undecided requests (submitted / triaged / needs_info / deferred) use decide() instead.
     */
    private const TRANSITIONS = [
        'approved' => [
            'in_development' => ['label' => 'In development', 'note' => false],
            'deferred'       => ['label' => 'Deferred',       'note' => true],
            'declined'       => ['label' => 'Declined',       'note' => true],
        ],
        'in_development' => [
            'released' => ['label' => 'Released', 'note' => false],
            'approved' => ['label' => null,       'note' => true],
            'deferred' => ['label' => 'Deferred', 'note' => true],
        ],
        'released' => [
            'in_development' => ['label' => 'Reopened — back in development', 'note' => true],
        ],
        'declined' => [
            'submitted' => ['label' => 'Reopened for review', 'note' => true],
        ],
    ];

    /** @return list<array{status:string,note_required:bool}> the statuses an administrator may move a decided request to */
    public function allowedTransitions(string $status): array
    {
        return collect(self::TRANSITIONS[$status] ?? [])
            ->map(fn ($rule, $to) => ['status' => $to, 'note_required' => $rule['note']])
            ->values()->all();
    }

    /**
     * Administrator moves a decided request to another status (build started, released, pulled back, reopened…).
     * The row is locked and its status re-checked, so a racing admin or the Claude Code agent gets a 409, never a double move.
     *
     * @throws \DomainException when the move is not allowed from the request's current status
     */
    public function updateStatus(SoftwareRequest $request, User $admin, string $to, ?string $note): SoftwareRequest
    {
        $note = $note !== null ? trim($note) : null;
        $note = $note === '' ? null : $note;

        DB::transaction(function () use ($request, $admin, $to, $note, &$rule, &$from) {
            $locked = SoftwareRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $rule = self::TRANSITIONS[$from][$to] ?? throw new \DomainException("Cannot move a request from {$from} to {$to}.");

            if ($rule['note'] && $note === null) {
                throw ValidationException::withMessages(['note' => 'A note is required for this change.']);
            }

            $changes = ['status' => $to];
            if (in_array($to, ['declined', 'deferred'], true)) {
                $changes += ['decision_note' => $note, 'decided_by' => $admin->id, 'decided_at' => now()];
            }
            if (in_array($to, ['in_development', 'released'], true) && $note !== null) {
                $changes['agent_note'] = $note;
            }

            $locked->update($changes);
            $this->addEvent($locked, 'status_changed', $note, $admin->id, ['from' => $from, 'to' => $to]);
        });

        $request->refresh();
        $this->forgetBadges($request);
        if ($rule['label'] !== null) {
            $this->notifyRequester($request, $rule['label'], $note);
        }

        return $request;
    }

    /**
     * Status write-back from the Claude Code pickup flow. Forward only: approved → in_development → released.
     *
     * @throws \DomainException on a move that is not allowed
     */
    public function agentTransition(SoftwareRequest $request, string $status, ?string $note): SoftwareRequest
    {
        $allowed = ['in_development' => ['approved', 'in_development'], 'released' => ['in_development']];
        if (! isset($allowed[$status]) || ! in_array($request->status, $allowed[$status], true)) {
            throw new \DomainException("Cannot move a request from {$request->status} to {$status}.");
        }

        $request->update(['status' => $status, 'agent_note' => $note ?? $request->agent_note]);
        $this->addEvent($request, $status === 'released' ? 'released' : 'agent_status', $note, null, ['status' => $status]);

        $this->forgetBadges($request);
        if ($status === 'released') {
            $this->notifyRequester($request, 'Released', $note);
        } elseif ($status === 'in_development') {
            $this->notifyRequester($request, 'In development', $note);
        }

        return $request;
    }

    public function requestTriage(SoftwareRequest $request): void
    {
        $request->update(['triage_status' => 'pending', 'triage_error' => null]);
        TriageSoftwareRequestJob::dispatch($request->id)->afterCommit();
    }

    /** A requester answers a clarification: the request goes back into the queue and is re-analysed. */
    public function addRequesterComment(SoftwareRequest $request, User $user, string $body): void
    {
        $this->addEvent($request, 'comment', $body, $user->id);

        if ($request->status === 'needs_info' && $request->user_id === $user->id) {
            $request->update(['status' => 'submitted']);
            $this->requestTriage($request);
            $this->forgetBadges($request);
            $this->notifyManagers($request, 'Requester replied', $user->name.' answered your clarification request.');
        }
    }

    /** Administrators and anyone holding software-requests.manage (the Administrator role bypasses the permission check). */
    public function managers()
    {
        return User::employees()
            ->where('status', '<>', 'inactive')
            ->whereHas('roles', fn ($q) => $q->where('name', 'Administrator')
                ->orWhereHas('permissions', fn ($p) => $p->where('name', 'software-requests.manage')))
            ->get();
    }

    /** Email + in-app (bell, push) to every manager; a failure here must never break the triggering action. */
    public function notifyManagers(SoftwareRequest $request, string $label, ?string $note = null): void
    {
        $this->forgetBadges($request);

        try {
            $url = route('software-requests.manage.review', $request);
            foreach ($this->managers() as $manager) {
                if ($manager->email) {
                    Mail::to($manager->email)->queue(new SoftwareRequestManagerMail($request, $manager, $label, $note));
                }
                NotificationService::notifyUser($manager, 'Software Request', $request->request_no, $label, $url, $note);
            }
        } catch (\Throwable $e) {
            logger()->error('Software request manager notification failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
    }

    /** Clear the sidebar badge caches for the requester and every manager. */
    public function forgetBadges(SoftwareRequest $request): void
    {
        Cache::forget('badge.swr_mine.u'.$request->user_id);
        foreach ($this->managers() as $manager) {
            Cache::forget('badge.swr_queue.u'.$manager->id);
        }
    }

    private function notifyRequester(SoftwareRequest $request, string $label, ?string $note): void
    {
        $owner = $request->reporter;
        if (! $owner) {
            return;
        }

        try {
            if ($owner->email) {
                Mail::to($owner->email)->queue(new SoftwareRequestDecisionMail($request, $label, $note));
            }
            NotificationService::notifyUser($owner, 'Software Request', $request->request_no, $label, route('software-requests.show', $request), $note);
        } catch (\Throwable $e) {
            logger()->error('Software request notification failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
    }

    public function mapRequest(SoftwareRequest $r, bool $forAdmin = false): array
    {
        $r->loadMissing(['reporter', 'attachments', 'events.actor']);

        $events = $r->events
            ->when(! $forAdmin, fn ($c) => $c->filter(fn ($e) => in_array($e->type, self::REQUESTER_VISIBLE_EVENTS, true)))
            ->map(fn ($e) => [
                'id'         => $e->id,
                'type'       => $e->type,
                'body'       => $e->body,
                'meta'       => $e->type === 'status_changed' ? $e->meta : null,
                'actor'      => $e->user_id ? ($e->actor?->name ?? 'User') : 'System',
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all();

        $out = [
            'id'            => $r->id,
            'request_no'    => $r->request_no,
            'type'          => $r->type,
            'title'         => $r->title,
            'description'   => $r->description,
            'module_key'    => $r->module_key,
            'module_label'  => $r->module_key ? config('software_requests.modules.' . $r->module_key, $r->module_key) : null,
            'justification' => $r->justification,
            'urgency'       => $r->urgency,
            'affected_roles' => $r->affected_roles,
            'status'        => $r->status,
            'decision_note' => $r->decision_note,
            'created_at'    => $r->created_at?->toIso8601String(),
            'reporter'      => ['name' => $r->reporter?->name],
            'attachments'   => $r->attachments->map(fn ($a) => [
                'id'    => $a->id,
                'kind'  => $a->kind,
                'name'  => $a->original_name,
                'mime'  => $a->mime,
                'size'  => $a->size,
                'url'   => route('software-requests.attachments.show', [$r, $a]),
            ])->values()->all(),
            'events'        => $events,
        ];

        if ($forAdmin) {
            $out += [
                'triage_status' => $r->triage_status,
                'triage'        => $r->triage,
                'triage_error'  => $r->triage_error,
                'plan_md'       => $r->plan_md,
                'agent_note'    => $r->agent_note,
            ];
        }

        return $out;
    }

    // ── Manager queue (datatable) ─────────────────────────────────────────────

    public const QUEUE_SORTS = ['request_no', 'title', 'type', 'requester', 'urgency', 'effort', 'risk', 'status', 'created_at'];

    /**
     * Rows for the manager queue, filtered and sorted. Effort and risk live inside the triage JSON, so the
     * whole filtered set is mapped and those two filters/sorts run here — the queue is hundreds of rows at most.
     *
     * @param  array<string,mixed>  $f  tab, statuses (array|null), search, type, urgency, status, triage_status, risk, effort, division, date_from, date_to, sort, dir
     * @return \Illuminate\Support\Collection<int,array<string,mixed>>
     */
    public function queueRows(array $f): \Illuminate\Support\Collection
    {
        $q = SoftwareRequest::with('reporter.division', 'decider:id,name');

        if (! empty($f['statuses'])) {
            $q->whereIn('status', $f['statuses']);
        }
        foreach (['type', 'urgency', 'status', 'triage_status'] as $col) {
            if (! empty($f[$col])) {
                $q->where($col, $f[$col]);
            }
        }
        if (! empty($f['division'])) {
            $q->whereHas('reporter', fn ($u) => $u->where('division_id', $f['division']));
        }
        if (! empty($f['search'])) {
            $term = '%'.addcslashes($f['search'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('request_no', 'like', $term)
                ->orWhere('title', 'like', $term)
                ->orWhere('description', 'like', $term)
                ->orWhereHas('reporter', fn ($u) => $u->where('name', 'like', $term)));
        }
        if (! empty($f['date_from'])) {
            $q->where('created_at', '>=', \Carbon\Carbon::parse($f['date_from'])->startOfDay());
        }
        if (! empty($f['date_to'])) {
            $q->where('created_at', '<=', \Carbon\Carbon::parse($f['date_to'])->endOfDay());
        }

        $rows = $q->get()->map(function ($r) {
            $levels = collect($r->triage['risks'] ?? [])->pluck('level');

            return [
                'id'            => $r->id,
                'request_no'    => $r->request_no,
                'title'         => $r->title,
                'type'          => $r->type,
                'module_key'    => $r->module_key,
                'urgency'       => $r->urgency,
                'status'        => $r->status,
                'deletable'     => ! in_array($r->status, SoftwareRequest::UNDELETABLE, true),
                'triage_status' => $r->triage_status,
                'effort'        => $r->triage['effort'] ?? null,
                'top_risk'      => $levels->contains('high') ? 'high' : ($levels->contains('medium') ? 'medium' : ($levels->isNotEmpty() ? 'low' : null)),
                'requester'     => $r->reporter?->name,
                'division'      => $r->reporter?->division?->division_name,
                'decided_by'    => $r->decider?->name,
                'decided_at'    => $r->decided_at?->toIso8601String(),
                'created_at'    => $r->created_at?->toIso8601String(),
            ];
        });

        if (! empty($f['risk'])) {
            $rows = $f['risk'] === 'none' ? $rows->whereNull('top_risk') : $rows->where('top_risk', $f['risk']);
        }
        if (! empty($f['effort'])) {
            $rows = $rows->where('effort', $f['effort']);
        }

        $sort = in_array($f['sort'] ?? null, self::QUEUE_SORTS, true) ? $f['sort'] : null;
        $desc = ($f['dir'] ?? 'asc') === 'desc';
        $rank = fn (array $order, ?string $v) => ($i = array_search($v, $order, true)) === false ? count($order) : $i;

        if ($sort === null) { // default: latest request first (urgency is a column the manager can sort by)
            return $rows->sortBy([
                fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']),
                fn ($a, $b) => strcmp((string) $b['request_no'], (string) $a['request_no']),
            ])->values();
        }

        $key = fn (array $r) => match ($sort) {
            'urgency' => $rank(['high', 'normal', 'low'], $r['urgency']),
            'effort'  => $rank(['S', 'M', 'L'], $r['effort']),
            'risk'    => $rank(['low', 'medium', 'high'], $r['top_risk']),
            'requester' => mb_strtolower((string) $r['requester']),
            'title'   => mb_strtolower((string) $r['title']),
            default   => (string) $r[$sort],
        };

        return $rows->sortBy($key, SORT_REGULAR, $desc)->values();
    }
}
