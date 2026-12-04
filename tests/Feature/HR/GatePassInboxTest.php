<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\HR\GatePassPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** QMS 4.10 in the Approvals Inbox and the approval timeline. */
class GatePassInboxTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private User $unitHead;
    private User $chief;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->chief = User::factory()->create(['badge_id' => '51001']);
        $role = Role::firstOrCreate(['name' => 'DivisionChief']);
        foreach (['hr.gatepass.view', 'hr.gatepass.approve'] as $name) {
            $role->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id);
        }
        $this->chief->roles()->attach($role);
        $division = Division::create(['division_name' => 'Div', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->chief->update(['division_id' => $division->id]);

        $this->unitHead = User::factory()->create(['badge_id' => '51002', 'division_id' => $division->id]);
        $office = Office::create(['name' => 'Office', 'division_id' => $division->id, 'unit_head' => $this->unitHead->id]);
        $this->employee = User::factory()->create(['badge_id' => '51003', 'division_id' => $division->id, 'office_id' => $office->id]);
    }

    private function pass(string $status, ?int $unitHeadId = null): GatePass
    {
        return GatePass::create([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $this->employee->badge_id,
            'gatepass_type' => 'Official Business', 'gatepass_timeout' => '08:00', 'gatepass_timein' => '17:00',
            'gatepass_date' => now()->addDay()->toDateString(), 'destination' => 'DepEd Caraga', 'purpose' => 'Submit report',
            'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '', 'time_consumed' => '',
            'status' => $status, 'unit_head_id' => $unitHeadId, 'form_rev' => 'rev2',
        ]);
    }

    private function gatePassIds(User $user): array
    {
        $tab = collect((new ApprovalInboxService($user))->getPendingItems())->firstWhere('type', 'gate_passes');

        return array_column($tab['items'] ?? [], 'id');
    }

    // ── Inbox visibility ─────────────────────────────────────────────────────

    public function test_unit_head_sees_only_their_unit_head_pending_passes(): void
    {
        $waiting = $this->pass('Unit Head Pending', $this->unitHead->id);
        $other = $this->pass('Unit Head Pending', User::factory()->create()->id);

        $this->assertSame([$waiting->id], $this->gatePassIds($this->unitHead));
        $this->assertNotContains($other->id, $this->gatePassIds($this->unitHead));
    }

    public function test_division_chief_sees_a_pass_only_after_the_unit_head_recommends(): void
    {
        $gp = $this->pass('Unit Head Pending', $this->unitHead->id);
        $this->assertNotContains($gp->id, $this->gatePassIds($this->chief));

        $gp->update(['status' => 'Pending']);
        $this->assertContains($gp->id, $this->gatePassIds($this->chief));
    }

    public function test_an_unrelated_user_sees_no_gate_pass_tab(): void
    {
        $this->pass('Unit Head Pending', $this->unitHead->id);

        $this->assertSame([], $this->gatePassIds(User::factory()->create()));
    }

    // ── Inbox actions ────────────────────────────────────────────────────────

    public function test_unit_head_approves_through_the_inbox(): void
    {
        $gp = $this->pass('Unit Head Pending', $this->unitHead->id);

        $this->actingAs($this->unitHead)->post("/inbox/gate_passes/{$gp->id}/approve")
            ->assertSessionHasNoErrors();

        $this->assertSame('Pending', DB::table('gatepass')->where('id', $gp->id)->value('status'));
    }

    public function test_unit_head_declines_through_the_inbox_with_a_reason(): void
    {
        $gp = $this->pass('Unit Head Pending', $this->unitHead->id);

        $this->actingAs($this->unitHead)->post("/inbox/gate_passes/{$gp->id}/decline", ['reason' => 'Not needed'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Unit Head Declined', DB::table('gatepass')->where('id', $gp->id)->value('status'));
    }

    public function test_a_different_user_cannot_act_on_it_through_the_inbox(): void
    {
        $gp = $this->pass('Unit Head Pending', $this->unitHead->id);

        $this->actingAs(User::factory()->create())->post("/inbox/gate_passes/{$gp->id}/approve")->assertForbidden();
        $this->assertSame('Unit Head Pending', DB::table('gatepass')->where('id', $gp->id)->value('status'));
    }

    public function test_division_chief_inbox_approval_is_final(): void
    {
        $gp = $this->pass('Pending', $this->unitHead->id);

        $this->actingAs($this->chief)->post("/inbox/gate_passes/{$gp->id}/approve")
            ->assertSessionHas('success', 'Gate pass approved.');

        $this->assertSame('Approved', DB::table('gatepass')->where('id', $gp->id)->value('status'));
    }

    // ── Approval timeline ────────────────────────────────────────────────────

    private function timeline(string $status, ?int $unitHeadId): array
    {
        $row = (object) [
            'id' => 1, 'status' => $status, 'unit_head_id' => $unitHeadId, 'requester_name' => 'Emp', 'requester_position' => 'Teacher',
            'gatepass_date' => '2026-12-01', 'created_at' => now(), 'date_time_approved' => '',
        ];

        return collect(GatePassPresenter::present($row)['timeline'])->mapWithKeys(fn ($s) => [$s['key'] => $s['state']])->all();
    }

    public function test_timeline_with_a_unit_head_waiting_on_the_unit_head(): void
    {
        $this->assertSame(['filed' => 'done', 'unit_head' => 'current', 'division_chief' => 'pending'], $this->timeline('Unit Head Pending', 5));
    }

    public function test_timeline_waiting_on_the_division_chief_after_the_unit_head(): void
    {
        $this->assertSame(['filed' => 'done', 'unit_head' => 'done', 'division_chief' => 'current'], $this->timeline('Pending', 5));
    }

    public function test_timeline_without_a_unit_head_has_no_unit_head_step(): void
    {
        $this->assertSame(['filed' => 'done', 'division_chief' => 'current'], $this->timeline('Pending', null));
    }

    public function test_timeline_after_final_division_chief_approval_has_no_campus_director_step(): void
    {
        $this->assertSame(['filed' => 'done', 'division_chief' => 'done'], collect($this->timeline('Approved', null))->map(fn ($s) => $s === 'skipped' ? 'done' : $s)->all());
    }

    public function test_timeline_keeps_the_campus_director_step_for_division_chief_requests_and_legacy_rows(): void
    {
        $this->assertArrayHasKey('ocd', $this->timeline('Division Approved', null));
        $this->assertSame('done', $this->timeline('OCD Approved', null)['ocd']);
    }

    // ── Gate Pass page ───────────────────────────────────────────────────────

    public function test_unit_head_sees_the_pass_with_an_actionable_flag_on_the_gate_pass_page(): void
    {
        $gp = $this->pass('Unit Head Pending', $this->unitHead->id);

        $this->actingAs($this->unitHead)->get(route('gatepass.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('rows', 1)
                ->where('rows.0.id', $gp->id)->where('rows.0.is_my_unit_head', true));
    }

    public function test_division_chief_page_does_not_offer_a_pass_still_with_the_unit_head(): void
    {
        $this->pass('Unit Head Pending', $this->unitHead->id);

        $this->actingAs($this->chief)->get(route('gatepass.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('rows', 0));
    }

    public function test_owner_can_still_edit_while_it_waits_for_the_unit_head(): void
    {
        $gp = $this->pass('Unit Head Pending', $this->unitHead->id);

        $this->actingAs($this->employee)->putJson(route('gatepass.update', $gp->id), ['purpose' => 'Updated purpose'])->assertOk();

        $this->assertSame('Updated purpose', $gp->fresh()->purpose);
    }
}
