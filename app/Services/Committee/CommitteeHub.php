<?php

namespace App\Services\Committee;

use App\Models\Committee;
use App\Models\CommitteeDocument;
use App\Models\CommitteeMeeting;
use App\Models\CommitteeMembershipLog;
use App\Models\Issuance;
use App\Models\IssuanceType;
use App\Models\User;

/** Builds the extra props of the committee detail page (overview, meetings, documents, issuances, timeline). */
class CommitteeHub
{
    public function __construct(
        private readonly CommitteeAccess $access,
        private readonly CommitteeInsights $insights,
        private readonly MeetingRecorderBridge $recorder,
    ) {}

    public function extras(Committee $c, User $user): array
    {
        $canIssue = $this->access->canDraftIssuance($user, $c);

        return [
            'can' => [
                'manage_catalog'  => $user->hasPermission('committees.manage'),
                'manage_roster'   => $this->access->canManageRoster($user, $c),
                'manage_meetings' => $this->access->canManageMeetings($user, $c),
                'upload_documents'=> $this->access->canUploadDocuments($user, $c),
                'draft_issuance'  => $canIssue,
                'sign_issuance'   => $this->access->canSignIssuance($user, $c),
                'manage_types'    => ! $c->isRevoked() && ($this->access->isAdmin($user) || $this->access->isChair($user, $c)),
                'delete_documents_any' => $this->access->isAdmin($user) || $this->access->isChair($user, $c),
            ],
            'signing'       => [
                'has_pin'       => ! empty($user->signature_pin),
                // Only the people who can sign need the signature preview; skip the S3 read for everyone else.
                'signature_uri' => $this->access->canSignIssuance($user, $c) ? app(\App\Services\DigitalSignatureService::class)->getSignatureDataUri($user) : null,
            ],
            'insights'      => $this->insights->forCommittee($c),
            'meetings'      => $this->meetings($c),
            'documents'     => $this->documents($c),
            'issuances'     => $canIssue || $this->access->isMember($user, $c) ? $this->issuances($c, $canIssue) : [],
            'issuanceTypes' => $this->types($c),
            'issuanceCode'  => $c->issuance_code,
            'membershipLog' => $this->membershipLog($c),
            'subCommittees' => $c->subCommittees()->with('head:id,name')->withCount('members')->get()
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'head' => $s->head?->name, 'members_count' => $s->members_count])->values(),
            'recorder'      => ['enabled' => $this->recorder->enabled()],
            'documentCategories' => CommitteeDocument::CATEGORIES,
        ];
    }

    private function meetings(Committee $c)
    {
        return CommitteeMeeting::with(['attendees.user:id,name', 'creator:id,name'])
            ->withCount('actionItems')
            ->where('committee_id', $c->id)
            ->orderByDesc('scheduled_at')
            ->limit(80)
            ->get()
            ->map(fn (CommitteeMeeting $m) => [
                'id'              => $m->id,
                'title'           => $m->title,
                'type'            => $m->type,
                'scheduled_at'    => $m->scheduled_at->toIso8601String(),
                'ends_at'         => $m->ends_at?->toIso8601String(),
                'venue'           => $m->venue,
                'meeting_link'    => $m->meeting_link,
                'agenda'          => $m->agenda,
                'status'          => $m->status,
                'quorum_required' => $m->quorum_required,
                'minutes_text'    => $m->minutes_text,
                'has_minutes_file'=> (bool) $m->minutes_path,
                'minutes_filename'=> $m->minutes_filename,
                'held_at'         => $m->held_at?->toIso8601String(),
                'recorder_meeting_id' => $m->recorder_meeting_id,
                'action_items_count'  => $m->action_items_count,
                'created_by'      => $m->creator?->name,
                'attendees'       => $m->attendees->map(fn ($a) => ['user_id' => $a->user_id, 'name' => $a->user?->name, 'status' => $a->status])->sortBy('name')->values(),
                'present_count'   => $m->attendees->where('status', 'present')->count(),
            ])->values();
    }

    private function documents(Committee $c)
    {
        return $c->documents()->with('uploader:id,name')->latest()->limit(200)->get()->map(fn (CommitteeDocument $d) => [
            'id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'file_name' => $d->file_name, 'mime' => $d->mime,
            'size' => $d->size, 'version_note' => $d->version_note, 'uploaded_by_id' => $d->uploaded_by,
            'uploaded_by' => $d->uploader?->name, 'created_at' => $d->created_at->toIso8601String(),
        ])->values();
    }

    private function issuances(Committee $c, bool $drafter)
    {
        return Issuance::with('creator:id,name')
            ->where('issuer_committee_id', $c->id)
            ->when(! $drafter, fn ($q) => $q->where('status', 'released'))
            ->latest()->limit(150)->get()->map(fn (Issuance $i) => [
                'id' => $i->id, 'type' => $i->type, 'type_label' => $i->type_label, 'control_number' => $i->control_number,
                'title' => $i->title, 'status' => $i->status, 'approval_mode' => $i->approval_mode,
                'released_at' => $i->released_at?->toIso8601String(), 'submitted_at' => $i->submitted_at?->toIso8601String(),
                'return_reason' => $i->return_reason, 'created_by' => $i->creator?->name, 'created_at' => $i->created_at?->toIso8601String(),
            ])->values();
    }

    private function types(Committee $c)
    {
        $used = Issuance::where('issuer_committee_id', $c->id)->orWhereIn('type', $c->issuanceTypes()->pluck('code'))->pluck('type')->unique()->flip();

        return IssuanceType::where(function ($q) use ($c) {
            $q->where(fn ($g) => $g->whereNull('committee_id')->whereNotNull('committee_mode'))->orWhere('committee_id', $c->id);
        })->orderBy('label')->get()->map(fn (IssuanceType $t) => [
            'code' => $t->code, 'label' => $t->label, 'description' => $t->description, 'series_padding' => $t->series_padding,
            'is_active' => $t->is_active, 'mode' => $t->committee_mode ?? 'ocd', 'owned' => $t->committee_id === $c->id,
            'in_use' => $used->has($t->code),
        ])->values();
    }

    private function membershipLog(Committee $c)
    {
        return CommitteeMembershipLog::with(['user:id,name', 'performer:id,name'])->where('committee_id', $c->id)
            ->latest()->limit(60)->get()->map(fn ($l) => [
                'id' => $l->id, 'action' => $l->action, 'user' => $l->user?->name, 'role' => $l->role, 'from_role' => $l->from_role,
                'by' => $l->performer?->name, 'note' => $l->note, 'created_at' => $l->created_at->toIso8601String(),
            ])->values();
    }
}
