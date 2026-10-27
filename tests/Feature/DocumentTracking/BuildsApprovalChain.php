<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Division;
use App\Models\Planning\CalendarActivity;
use App\Services\Planning\CalendarProposalService;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentTypeRoutingStep;
use App\Models\Role;
use App\Models\User;

/** Fixtures for the Activity Proposal approval chain: DC of filer → Accountant → Budget Officer → FAD Chief → Campus Director. */
trait BuildsApprovalChain
{
    protected function user(array $over = []): User
    {
        return User::factory()->create(array_merge(['status' => 'active', 'account_type' => 'employee'], $over));
    }

    /** A user holding $roleName. */
    protected function holder(string $roleName, array $over = []): User
    {
        $u = $this->user($over);
        $u->roles()->attach(Role::firstOrCreate(['name' => $roleName])->id);

        return $u;
    }

    /** A division with a chief, and a filer who belongs to it. */
    protected function filerWithChief(): array
    {
        $chief = $this->user();
        $division = Division::create(['division_name' => 'CID Division', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $chief->update(['division_id' => $division->id]); // a chief belongs to their own division
        $filer = $this->user(['division_id' => $division->id]);

        return [$filer, $chief, $division];
    }

    /** The Activity Proposal chain: DC of filer → Accountant → Budget Officer → FAD Chief → Campus Director. */
    protected function chainType(): DocumentType
    {
        $t = DocumentType::create(['name' => 'Activity Proposal', 'code' => 'APR', 'lead_time_hours' => 24, 'routing_type' => 'sequential', 'applicable_to' => 'internal']);
        $steps = [
            ['filer_division_chief', null, 'Approve', 'Approve the proposal'],
            ['role', 'Accountant', 'Certify availability of funds', 'Certify the availability of funds'],
            ['role', 'Budget Officer', 'Certify availability of funds', 'Certify the budget'],
            ['role', 'FAD Chief', 'Approve', 'Approve the proposal'],
            ['role', 'OCD', 'Final approval', 'Final approval of the proposal'],
        ];
        foreach ($steps as $i => [$mode, $role, $label, $action]) {
            DocumentTypeRoutingStep::create([
                'document_type_id' => $t->id, 'step_order' => $i + 1, 'action_required' => $action, 'lead_time_hours' => 24,
                'receiver_mode' => $mode, 'role_name' => $role, 'step_kind' => 'approval', 'decision_label' => $label,
            ]);
        }

        return $t->fresh('routingSteps');
    }

    protected function holdersForAllRoles(): array
    {
        return [
            'acct' => $this->holder('Accountant'), 'bo' => $this->holder('Budget Officer'),
            'fad' => $this->holder('FAD Chief'), 'ocd' => $this->holder('OCD'),
        ];
    }

    /** File a document of $type as $filer through the real endpoint. */
    protected function fileDocument(DocumentType $type, User $filer, array $over = []): Document
    {
        $this->actingAs($filer)->postJson(route('document-tracking.store'), array_merge([
            'origin_type' => 'internal', 'document_type_id' => $type->id, 'subject' => 'Proposal '.uniqid(), 'priority' => 'Normal', 'urgency' => 'Normal',
        ], $over))->assertRedirect();

        return Document::latest('id')->firstOrFail();
    }

    /** A calendar-linked proposal filed through the chain. Returns [filer, doc, entry, proposal, approvers...]. */
    protected function filedCalendarProposal(array $coIds = []): array
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $type = $this->chainType();
        $type->forceFill(['requires_calendar' => true])->save();
        $entry = CalendarActivity::create(['kind' => 'activity', 'title' => 'Science Fair', 'status' => 'programmed', 'budget' => 10000, 'budget_remaining' => 10000, 'source' => 'planning', 'proponent_id' => $filer->id]);
        $entry->dates()->create(['date' => '2027-08-02']);
        $svc = app(CalendarProposalService::class);
        $p = $svc->start($filer, ['activity_id' => $entry->id, 'title' => 'Science Fair', 'budget' => 10000]);
        $svc->selectDates($p, ['2027-08-16']);
        $doc = $this->fileDocument($type, $filer, ['calendar_proposal_id' => $p->id] + ($coIds ? ['co_proponent_ids' => $coIds] : []));

        return [$filer, $doc, $entry, $p, $chief, $h];
    }
}
