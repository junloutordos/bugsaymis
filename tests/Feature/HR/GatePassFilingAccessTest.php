<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GatePassFilingAccessTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function user(array $permissions = ['hr.gatepass.view'], array $attrs = [], ?string $roleName = null): User
    {
        $user = User::factory()->create(array_merge(['badge_id' => (string) random_int(100000, 999999)], $attrs));

        $role = Role::create(['name' => $roleName ?? 'GP Role '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function division(User $chief): Division
    {
        return Division::create([
            'division_name'     => 'Div '.uniqid(),
            'acronym'           => 'TD',
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);
    }

    private function gatePass(User $owner, array $overrides = []): GatePass
    {
        return GatePass::create(array_merge([
            'controlno'          => 'GP-'.uniqid(),
            'badgeNumber'        => (int) $owner->badge_id,
            'gatepass_type'      => 'Official Business',
            'gatepass_timeout'   => '08:00',
            'gatepass_timein'    => '17:00',
            'gatepass_date'      => now()->addDay()->toDateString(),
            'destination'        => 'DepEd Caraga',
            'purpose'            => 'Submit report',
            'date_time_approved' => '',
            'actual_timeout'     => '',
            'actual_timein'      => '',
            'time_consumed'      => '',
            'status'             => 'Pending',
        ], $overrides));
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

    // ── Filing ───────────────────────────────────────────────────────────────

    public function test_division_chief_can_file_and_it_skips_division_approval(): void
    {
        Mail::fake();
        $chief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve'], [], 'DivisionChief');
        $this->division($chief);

        $this->actingAs($chief)
            ->postJson(route('gatepass.store'), $this->payload())
            ->assertCreated()
            ->assertJsonPath('row.status', 'Division Approved');
    }

    // ── Index payload ────────────────────────────────────────────────────────

    public function test_chief_sees_own_and_division_rows_with_flags_but_not_other_divisions(): void
    {
        $chief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve'], [], 'DivisionChief');
        $division = $this->division($chief);
        $member = $this->user([], ['division_id' => $division->id]);

        $otherChief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve']);
        $otherDivision = $this->division($otherChief);
        $outsider = $this->user([], ['division_id' => $otherDivision->id]);

        $own     = $this->gatePass($chief, ['status' => 'Division Approved']);
        $pending = $this->gatePass($member);
        $this->gatePass($outsider);

        $this->actingAs($chief)->get(route('gatepass.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('isDivisionChief', true)
                ->has('rows', 2)
                ->where('rows', fn ($rows) => collect($rows)->contains(fn ($r) => $r['id'] === $own->id && $r['is_own'] === true && $r['is_my_division'] === false)
                    && collect($rows)->contains(fn ($r) => $r['id'] === $pending->id && $r['is_own'] === false && $r['is_my_division'] === true)));
    }

    public function test_user_without_a_division_never_falls_through_to_seeing_everyone(): void
    {
        // Holds the DivisionChief role but is not assigned as any division's chief.
        $roleOnlyChief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve'], [], 'DivisionChief');
        $someone = $this->user();
        $mine = $this->gatePass($roleOnlyChief);
        $this->gatePass($someone);

        $this->actingAs($roleOnlyChief)->get(route('gatepass.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('isDivisionChief', false)
                ->has('rows', 1)
                ->where('rows.0.id', $mine->id));
    }

    public function test_hr_with_force_permission_still_sees_every_gate_pass(): void
    {
        $hr = $this->user(['hr.gatepass.view', 'hr.gatepass.approve', 'hr.gatepass.cancel.force']);
        $this->gatePass($this->user());
        $this->gatePass($this->user());

        $this->actingAs($hr)->get(route('gatepass.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('rows', 2));
    }

    // ── update() authorization ───────────────────────────────────────────────

    public function test_chief_can_approve_pending_gate_pass_in_own_division(): void
    {
        Mail::fake();
        $chief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve'], [], 'DivisionChief');
        $division = $this->division($chief);
        $gp = $this->gatePass($this->user([], ['division_id' => $division->id]));

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Approved'])->assertOk();

        // QMS 4.10: the Division Chief's approval is final.
        $this->assertSame('Approved', $gp->fresh()->status);
    }

    public function test_chief_cannot_approve_a_gate_pass_from_another_division(): void
    {
        $chief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve'], [], 'DivisionChief');
        $this->division($chief);
        $otherChief = $this->user();
        $otherDivision = $this->division($otherChief);
        $gp = $this->gatePass($this->user([], ['division_id' => $otherDivision->id]));

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Approved'])->assertStatus(403);

        $this->assertSame('Pending', $gp->fresh()->status);
    }

    public function test_chief_cannot_approve_their_own_gate_pass(): void
    {
        $chief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve'], [], 'DivisionChief');
        $division = $this->division($chief);
        $chief->update(['division_id' => $division->id]);
        $gp = $this->gatePass($chief);

        // The status field is simply ignored for the owner — they are not entitled to change it.
        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'OCD Approved']);

        $this->assertSame('Pending', $gp->fresh()->status);
    }

    public function test_chief_cannot_rewrite_status_of_an_already_decided_gate_pass(): void
    {
        $chief = $this->user(['hr.gatepass.view', 'hr.gatepass.approve'], [], 'DivisionChief');
        $division = $this->division($chief);
        $gp = $this->gatePass($this->user([], ['division_id' => $division->id]), ['status' => 'OCD Approved']);

        $this->actingAs($chief)->putJson(route('gatepass.update', $gp->id), ['status' => 'Division Declined'])->assertStatus(422);

        $this->assertSame('OCD Approved', $gp->fresh()->status);
    }

    public function test_owner_can_edit_form_fields_while_pending_but_never_status(): void
    {
        $owner = $this->user();
        $gp = $this->gatePass($owner);

        $this->actingAs($owner)->putJson(route('gatepass.update', $gp->id), ['purpose' => 'Updated purpose', 'status' => 'OCD Approved'])->assertOk();

        $gp->refresh();
        $this->assertSame('Updated purpose', $gp->purpose);
        $this->assertSame('Pending', $gp->status);
    }

    public function test_stranger_cannot_edit_someone_elses_gate_pass(): void
    {
        $gp = $this->gatePass($this->user());
        $stranger = $this->user();

        $this->actingAs($stranger)->putJson(route('gatepass.update', $gp->id), ['purpose' => 'Hijacked'])->assertStatus(403);

        $this->assertSame('Submit report', $gp->fresh()->purpose);
    }

    public function test_hr_can_record_actual_times_but_the_owner_cannot(): void
    {
        $owner = $this->user(['hr.gatepass.view', 'hr.gatepass.approve', 'hr.gatepass.cancel.force']);
        $hr = $this->user(['hr.gatepass.view', 'hr.gatepass.approve', 'hr.gatepass.cancel.force']);
        $gp = $this->gatePass($owner, ['status' => 'OCD Approved']);

        $this->actingAs($owner)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '08:05', 'actual_timein' => '11:55'])->assertStatus(403);
        $this->assertSame('', (string) $gp->fresh()->actual_timeout);

        $this->actingAs($hr)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '08:05', 'actual_timein' => '11:55'])->assertOk();
        $this->assertSame('08:05', $gp->fresh()->actual_timeout);
        $this->assertSame('OCD Approved', $gp->fresh()->status);
    }
}
