<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\DocumentType;
use App\Models\DocumentTypeRoutingStep;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ApprovalTypesTest extends TestCase
{
    use RefreshDatabase, BuildsApprovalChain;

    private function admin()
    {
        return $this->holder('Administrator');
    }

    private function type(string $routing = 'manual'): DocumentType
    {
        return DocumentType::create(['name' => 'Activity Proposal', 'code' => 'APR', 'lead_time_hours' => 24, 'routing_type' => $routing, 'applicable_to' => 'internal']);
    }

    private function step(array $over = []): array
    {
        return array_merge(['action_required' => 'Approve the proposal', 'lead_time_hours' => 24, 'receiver_mode' => 'filer_division_chief', 'step_kind' => 'approval', 'decision_label' => 'Approve'], $over);
    }

    public function test_an_approval_step_for_the_filers_division_chief_can_be_added_and_makes_the_type_sequential(): void
    {
        $type = $this->type('manual');

        $this->actingAs($this->admin())->post(route('document-tracking.types.steps.store', $type), $this->step())->assertRedirect();

        $s = DocumentTypeRoutingStep::firstOrFail();
        $this->assertSame('filer_division_chief', $s->receiver_mode);
        $this->assertSame('approval', $s->step_kind);
        $this->assertSame('Approve', $s->decision_label);
        $this->assertNull($s->assigned_user_id);
        $this->assertSame('sequential', $type->fresh()->routing_type);
    }

    public function test_role_steps_need_an_existing_role_and_the_mode_must_be_known(): void
    {
        $type = $this->type();
        Role::firstOrCreate(['name' => 'Accountant']);

        $this->actingAs($this->admin())->postJson(route('document-tracking.types.steps.store', $type), $this->step(['receiver_mode' => 'role']))
            ->assertUnprocessable()->assertJsonValidationErrors('role_name');
        $this->actingAs($this->admin())->postJson(route('document-tracking.types.steps.store', $type), $this->step(['receiver_mode' => 'role', 'role_name' => 'Nobody']))
            ->assertUnprocessable()->assertJsonValidationErrors('role_name');
        $this->actingAs($this->admin())->postJson(route('document-tracking.types.steps.store', $type), $this->step(['receiver_mode' => 'telepathy']))
            ->assertUnprocessable()->assertJsonValidationErrors('receiver_mode');

        $this->actingAs($this->admin())->post(route('document-tracking.types.steps.store', $type), $this->step(['receiver_mode' => 'role', 'role_name' => 'Accountant', 'decision_label' => 'Certify availability of funds']))->assertRedirect();
        $this->assertSame('Accountant', DocumentTypeRoutingStep::firstOrFail()->role_name);
    }

    public function test_old_style_steps_without_the_new_fields_still_work_and_a_blank_approval_label_defaults_to_approve(): void
    {
        $type = $this->type('sequential');
        $u = $this->user();

        $this->actingAs($this->admin())->post(route('document-tracking.types.steps.store', $type), ['assigned_user_id' => $u->id, 'action_required' => 'Review', 'lead_time_hours' => 24])->assertRedirect();
        $old = DocumentTypeRoutingStep::firstOrFail();
        $this->assertSame('user', $old->receiver_mode);
        $this->assertSame('action', $old->step_kind);

        $this->actingAs($this->admin())->post(route('document-tracking.types.steps.store', $type), $this->step(['decision_label' => '']))->assertRedirect();
        $this->assertSame('Approve', DocumentTypeRoutingStep::where('step_kind', 'approval')->firstOrFail()->decision_label);
    }

    public function test_a_step_can_be_switched_to_another_receiver_mode(): void
    {
        $type = $this->type('sequential');
        $this->actingAs($this->admin())->post(route('document-tracking.types.steps.store', $type), $this->step());
        $step = DocumentTypeRoutingStep::firstOrFail();
        Role::firstOrCreate(['name' => 'FAD Chief']);

        $this->actingAs($this->admin())->put(route('document-tracking.types.steps.update', $step), $this->step(['receiver_mode' => 'role', 'role_name' => 'FAD Chief', 'step_order' => 1]))->assertRedirect();

        $this->assertSame('role', $step->fresh()->receiver_mode);
        $this->assertSame('FAD Chief', $step->fresh()->role_name);
    }

    public function test_the_types_screen_and_filing_form_receive_the_step_fields_and_roles(): void
    {
        $type = $this->type('sequential');
        Role::firstOrCreate(['name' => 'Accountant']);
        $this->actingAs($this->admin())->post(route('document-tracking.types.steps.store', $type), $this->step());

        $this->actingAs($this->admin())->get(route('document-tracking.types.index'))->assertInertia(fn (Assert $p) => $p
            ->where('documentTypes.0.routing_steps.0.step_kind', 'approval')
            ->where('documentTypes.0.routing_steps.0.receiver_mode', 'filer_division_chief')
            ->where('documentTypes.0.routing_steps.0.decision_label', 'Approve')
            ->where('roles', fn ($roles) => collect($roles)->contains('Accountant')));

        $this->actingAs($this->admin())->get(route('document-tracking.index'))->assertInertia(fn (Assert $p) => $p
            ->where('documentTypes.0.routing_steps.0.step_kind', 'approval'));
    }

    public function test_the_document_page_carries_routing_decisions_and_co_proponents(): void
    {
        [$filer] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $co = $this->user();
        $doc = $this->fileDocument($this->chainType(), $filer, ['co_proponent_ids' => [$co->id]]);

        $this->actingAs($filer)->get(route('document-tracking.show', $doc))->assertInertia(fn (Assert $p) => $p
            ->where('document.co_proponents.0.id', $co->id)
            ->where('document.routings.0.step_kind', 'approval')
            ->where('document.routings.0.step_label', 'Approve')
            ->has('document.routings.0.decision'));
    }

    public function test_only_document_admins_can_manage_types_and_routing_steps(): void
    {
        $type = $this->type('sequential');
        $step = DocumentTypeRoutingStep::create(['document_type_id' => $type->id, 'step_order' => 1, 'action_required' => 'Review', 'lead_time_hours' => 24]);
        $viewer = $this->user();
        $role = Role::firstOrCreate(['name' => 'Staff']);
        $role->permissions()->syncWithoutDetaching([\App\Models\Permission::firstOrCreate(['name' => 'documents.view'], ['module' => 'Documents'])->id]);
        $viewer->roles()->attach($role->id);

        $attempts = [
            ['get', route('document-tracking.types.index'), []],
            ['post', route('document-tracking.types.store'), ['name' => 'X', 'code' => 'XX', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']],
            ['put', route('document-tracking.types.update', $type), ['name' => 'X', 'code' => 'XX', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']],
            ['delete', route('document-tracking.types.destroy', $type), []],
            ['post', route('document-tracking.types.steps.store', $type), $this->step()],
            ['put', route('document-tracking.types.steps.update', $step), $this->step(['step_order' => 1])],
            ['delete', route('document-tracking.types.steps.destroy', $step), []],
        ];
        foreach ($attempts as [$method, $url, $payload]) {
            $this->actingAs($viewer)->json($method, $url, $payload)->assertForbidden();
        }
        $this->assertSame(1, DocumentTypeRoutingStep::count());
        $this->assertSame('APR', $type->fresh()->code);
    }
}
