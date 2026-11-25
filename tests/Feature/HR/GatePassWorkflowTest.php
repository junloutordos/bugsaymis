<?php

namespace Tests\Feature\HR;

use App\Mail\GatePassCreatedMail;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** QMS 4.10: Unit Head recommends → Division Chief approves (final); Campus Director only for a Division Chief's own request. */
class GatePassWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attrs = [], array $permissions = ['hr.gatepass.view'], ?string $roleName = null): User
    {
        $user = User::factory()->create(array_merge(['badge_id' => (string) random_int(100000, 999999)], $attrs));
        $role = Role::firstOrCreate(['name' => $roleName ?? 'GP Role '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id]);
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function division(?User $chief = null, string $name = null): Division
    {
        return Division::create(['division_name' => $name ?? 'Div '.uniqid(), 'acronym' => 'TD', 'division_chief_id' => $chief?->id, 'status' => 'active']);
    }

    /** A staff member in a division with a chief, optionally with a Unit Head via the Data Management office. */
    private function staff(?User $unitHead = null): array
    {
        $chief = $this->user(['email' => 'chief'.uniqid().'@crc.pshs.edu.ph'], ['hr.gatepass.view', 'hr.gatepass.approve'], 'DivisionChief');
        $division = $this->division($chief);
        $attrs = ['division_id' => $division->id, 'email' => 'staff'.uniqid().'@crc.pshs.edu.ph'];
        if ($unitHead) {
            $attrs['office_id'] = Office::create(['name' => 'Office '.uniqid(), 'division_id' => $division->id, 'unit_head' => $unitHead->id])->id;
        }

        return [$this->user($attrs), $chief, $division];
    }

    private function payload(): array
    {
        return [
            'gatepass_type'    => 'Official Business',
            'gatepass_date'    => now()->addDay()->toDateString(),
            'gatepass_timeout' => '08:00',
            'gatepass_timein'  => '12:00',
            'destination'      => 'DepEd Caraga',
            'purpose'          => 'Submit report',
        ];
    }

    // ── Task 4: filing routes by who the employee reports to ─────────────────

    public function test_staff_with_a_unit_head_goes_to_the_unit_head_first(): void
    {
        Mail::fake();
        $unitHead = $this->user(['email' => 'uh@crc.pshs.edu.ph']);
        [$staff, $chief] = $this->staff($unitHead);

        $res = $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())->assertCreated();

        $res->assertJsonPath('row.status', 'Unit Head Pending');
        $gp = GatePass::find($res->json('row.id'));
        $this->assertSame($unitHead->id, (int) $gp->unit_head_id);
        $this->assertSame('rev2', $gp->form_rev);
        Mail::assertSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo('uh@crc.pshs.edu.ph'));
        Mail::assertNotSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo($chief->email));
    }

    public function test_staff_without_a_unit_head_goes_straight_to_the_division_chief(): void
    {
        Mail::fake();
        [$staff, $chief] = $this->staff();

        $res = $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())->assertCreated();

        $res->assertJsonPath('row.status', 'Pending');
        $gp = GatePass::find($res->json('row.id'));
        $this->assertNull($gp->unit_head_id);
        $this->assertSame('rev2', $gp->form_rev);
        Mail::assertSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo($chief->email));
    }

    public function test_unit_head_filing_their_own_pass_skips_the_unit_head_step(): void
    {
        Mail::fake();
        $chief = $this->user(['email' => 'c'.uniqid().'@crc.pshs.edu.ph'], ['hr.gatepass.view', 'hr.gatepass.approve'], 'DivisionChief');
        $division = $this->division($chief);
        $head = $this->user(['division_id' => $division->id, 'email' => 'h'.uniqid().'@crc.pshs.edu.ph']);
        $head->update(['office_id' => Office::create(['name' => 'O'.uniqid(), 'division_id' => $division->id, 'unit_head' => $head->id])->id]);

        $this->actingAs($head)->postJson(route('gatepass.store'), $this->payload())
            ->assertCreated()->assertJsonPath('row.status', 'Pending');
    }

    public function test_division_chief_request_goes_to_the_campus_director(): void
    {
        Mail::fake();
        $chief = $this->user(['email' => 'c'.uniqid().'@crc.pshs.edu.ph'], ['hr.gatepass.view', 'hr.gatepass.approve'], 'DivisionChief');
        $this->division($chief);
        $ocd = $this->user(['email' => 'ocd@crc.pshs.edu.ph'], ['hr.gatepass.view'], 'OCD');

        $res = $this->actingAs($chief)->postJson(route('gatepass.store'), $this->payload())->assertCreated();

        $res->assertJsonPath('row.status', 'Division Approved');
        $this->assertSame('rev2', GatePass::find($res->json('row.id'))->form_rev);
        Mail::assertSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo('ocd@crc.pshs.edu.ph'));
    }

    public function test_ocd_division_staff_request_goes_to_the_campus_director(): void
    {
        Mail::fake();
        $division = $this->division(null, 'Office of the Campus Director');
        $staff = $this->user(['division_id' => $division->id]);
        $this->user(['email' => 'ocd@crc.pshs.edu.ph'], ['hr.gatepass.view'], 'OCD');

        $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())
            ->assertCreated()->assertJsonPath('row.status', 'Division Approved');
    }

    // ── Task 5: Unit Head decision ───────────────────────────────────────────

    /** A pass waiting on $unitHead (the staff member files it through the real endpoint). */
    private function pendingWithUnitHead(User $unitHead): array
    {
        [$staff, $chief] = $this->staff($unitHead);
        $id = $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())->json('row.id');

        return [GatePass::find($id), $staff, $chief];
    }

    private function uhUser(array $attrs = []): User
    {
        return $this->user(array_merge(['email' => 'uh'.uniqid().'@crc.pshs.edu.ph'], $attrs));
    }

    public function test_unit_head_approves_and_it_moves_to_the_division_chief(): void
    {
        Mail::fake();
        $uh = $this->uhUser();
        [$gp, , $chief] = $this->pendingWithUnitHead($uh);

        $this->actingAs($uh)->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'approve'])->assertOk();

        $gp->refresh();
        $this->assertSame('Pending', $gp->status);
        $this->assertNotNull($gp->unit_head_acted_at);
        $this->assertDatabaseHas('digital_signatures', ['signable_type' => GatePass::class, 'signable_id' => $gp->id, 'signer_id' => $uh->id]);
        Mail::assertSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo($chief->email));
    }

    public function test_unit_head_decline_needs_a_reason_and_declines_the_pass(): void
    {
        Mail::fake();
        $uh = $this->uhUser();
        [$gp] = $this->pendingWithUnitHead($uh);

        $this->actingAs($uh)->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'reject'])->assertStatus(422);
        $this->assertSame('Unit Head Pending', $gp->fresh()->status);

        $this->actingAs($uh)->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'reject', 'reason' => 'Not needed'])->assertOk();
        $gp->refresh();
        $this->assertSame('Unit Head Declined', $gp->status);
        $this->assertSame('Not needed', $gp->remarks);
    }

    public function test_only_the_assigned_unit_head_can_decide(): void
    {
        Mail::fake();
        [$gp] = $this->pendingWithUnitHead($this->uhUser());

        $this->actingAs($this->uhUser())->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'approve'])->assertForbidden();
        $this->assertSame('Unit Head Pending', $gp->fresh()->status);
    }

    public function test_unit_head_cannot_decide_their_own_pass(): void
    {
        Mail::fake();
        $uh = $this->uhUser();
        [$gp] = $this->pendingWithUnitHead($uh);
        $gp->update(['badgeNumber' => (int) $uh->badge_id]);

        $this->actingAs($uh)->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'approve'])->assertForbidden();
    }

    public function test_only_a_unit_head_pending_pass_can_be_decided(): void
    {
        Mail::fake();
        $uh = $this->uhUser();
        [$gp] = $this->pendingWithUnitHead($uh);
        $gp->update(['status' => 'Pending']);

        $this->actingAs($uh)->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'approve'])->assertStatus(422);
    }

    public function test_wrong_pin_leaves_the_status_unchanged(): void
    {
        Mail::fake();
        $uh = $this->uhUser(['signature_pin' => \Illuminate\Support\Facades\Hash::make('123456')]);
        [$gp] = $this->pendingWithUnitHead($uh);

        $this->actingAs($uh)->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'approve', 'pin' => '000000'])->assertStatus(422);
        $this->assertSame('Unit Head Pending', $gp->fresh()->status);

        $this->actingAs($uh)->postJson(route('gatepass.unit-head.decide', $gp->id), ['action' => 'approve', 'pin' => '123456'])->assertOk();
        $this->assertSame('Pending', $gp->fresh()->status);
    }

    // ── Task 6: the Division Chief's approval is final ───────────────────────

    private function pendingForChief(): array
    {
        [$staff, $chief] = $this->staff();
        $id = $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())->json('row.id');

        return [GatePass::find($id), $staff, $chief];
    }

    public function test_division_chief_in_app_approval_is_final_and_signed(): void
    {
        Mail::fake();
        [$gp, $staff, $chief] = $this->pendingForChief();
        $ocd = $this->user(['email' => 'ocd@crc.pshs.edu.ph', 'role_id' => 7], ['hr.gatepass.view'], 'OCD');

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Approved'])->assertOk();

        $this->assertSame('Approved', $gp->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', ['signable_type' => GatePass::class, 'signable_id' => $gp->id, 'signer_id' => $chief->id]);
        Mail::assertSent(\App\Mail\GatePassStatusMail::class, fn ($m) => $m->hasTo($staff->email) && $m->status === 'Approved');
        Mail::assertNotSent(\App\Mail\GatePassStatusMail::class, fn ($m) => $m->hasTo('ocd@crc.pshs.edu.ph'));
    }

    public function test_division_chief_cannot_approve_while_it_waits_on_the_unit_head(): void
    {
        Mail::fake();
        [$gp, , $chief] = $this->pendingWithUnitHead($this->uhUser());

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Approved'])->assertStatus(422);

        $this->assertSame('Unit Head Pending', $gp->fresh()->status);
    }

    public function test_division_chief_email_link_approves_to_final_and_not_before_the_unit_head(): void
    {
        Mail::fake();
        [$gp, $staff, $chief] = $this->pendingForChief();
        $url = \Illuminate\Support\Facades\URL::signedRoute('gatepass.approve', ['id' => $gp->id, 'chief' => $chief->id]);

        $this->get($url)->assertOk();

        $this->assertSame('Approved', $gp->fresh()->status);
        Mail::assertSent(\App\Mail\GatePassStatusMail::class, fn ($m) => $m->hasTo($staff->email));

        [$waiting, , $chief2] = $this->pendingWithUnitHead($this->uhUser());
        $this->get(\Illuminate\Support\Facades\URL::signedRoute('gatepass.approve', ['id' => $waiting->id, 'chief' => $chief2->id]))->assertOk();
        $this->assertSame('Unit Head Pending', $waiting->fresh()->status);
    }

    public function test_legacy_division_approved_pass_still_completes_through_the_campus_director(): void
    {
        Mail::fake();
        [$gp] = $this->pendingForChief();
        $gp->update(['status' => 'Division Approved']);
        $ocd = $this->user(['email' => 'ocd2@crc.pshs.edu.ph'], ['hr.gatepass.view'], 'OCD');

        $res = $this->actingAs($ocd)->postJson(route('gatepass.ocd-action', $gp->id), ['action' => 'approve']);
        $this->assertTrue($res->isRedirection(), 'ocd in-app action redirects back: '.$res->getStatusCode());
        $this->assertSame('OCD Approved', $gp->fresh()->status);
    }

    // ── Final-review fixes ───────────────────────────────────────────────────

    public function test_a_unit_head_who_is_also_the_division_chief_does_not_approve_twice(): void
    {
        Mail::fake();
        $chief = $this->user(['email' => 'c'.uniqid().'@crc.pshs.edu.ph'], ['hr.gatepass.view', 'hr.gatepass.approve'], 'DivisionChief');
        $division = $this->division($chief);
        $office = Office::create(['name' => 'O'.uniqid(), 'division_id' => $division->id, 'unit_head' => $chief->id]);
        $staff = $this->user(['division_id' => $division->id, 'office_id' => $office->id, 'email' => 's'.uniqid().'@crc.pshs.edu.ph']);

        $res = $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())->assertCreated();

        $res->assertJsonPath('row.status', 'Pending');
        $this->assertNull(GatePass::find($res->json('row.id'))->unit_head_id);
    }

    public function test_a_unit_head_declined_pass_cannot_be_cancelled(): void
    {
        Mail::fake();
        $uh = $this->uhUser();
        [$gp, $staff] = $this->pendingWithUnitHead($uh);
        $gp->update(['status' => 'Unit Head Declined']);

        $this->actingAs($staff)->postJson(route('gatepass.cancel.request', $gp->id), ['reason' => 'No longer needed at all'])->assertStatus(422);
    }

    // ── Division Chief signs with the PIN before the pass is approved ────────

    private function chiefWithPin(): array
    {
        [$gp, $staff, $chief] = $this->pendingForChief();
        $chief->update(['signature_pin' => \Illuminate\Support\Facades\Hash::make('123456')]);

        return [$gp, $staff, $chief->fresh()];
    }

    public function test_division_chief_with_a_pin_cannot_approve_with_a_wrong_or_missing_pin(): void
    {
        Mail::fake();
        [$gp, , $chief] = $this->chiefWithPin();

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Approved', 'pin' => '000000'])->assertStatus(422);
        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Approved'])->assertStatus(422);

        $this->assertSame('Pending', $gp->fresh()->status);
        $this->assertDatabaseMissing('digital_signatures', ['signable_type' => GatePass::class, 'signable_id' => $gp->id, 'signer_id' => $chief->id]);
    }

    public function test_division_chief_with_the_right_pin_approves_and_signs(): void
    {
        Mail::fake();
        [$gp, , $chief] = $this->chiefWithPin();

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Approved', 'pin' => '123456'])->assertOk();

        $this->assertSame('Approved', $gp->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', ['signable_type' => GatePass::class, 'signable_id' => $gp->id, 'signer_id' => $chief->id]);
    }

    public function test_a_wrong_pin_in_the_inbox_does_not_approve_either(): void
    {
        Mail::fake();
        [$gp, , $chief] = $this->chiefWithPin();

        $this->actingAs($chief)->post("/inbox/gate_passes/{$gp->id}/approve", ['pin' => '000000'])->assertSessionHasErrors('message');

        $this->assertSame('Pending', $gp->fresh()->status);
    }

    public function test_declining_needs_no_pin(): void
    {
        Mail::fake();
        [$gp, , $chief] = $this->chiefWithPin();

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Declined', 'decline_reason' => 'No'])->assertOk();

        $this->assertSame('Division Declined', $gp->fresh()->status);
    }
}
