<?php

namespace Tests\Feature\Approvals;

use App\Mail\GatePassCreatedMail;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** ERR-2026-0201: the inbox flashed "Gate pass approved." even when GatePassController::update() refused. */
class InboxGatePassDecisionTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private User $chief;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->chief = User::factory()->create(['badge_id' => '41001']);
        $role = Role::firstOrCreate(['name' => 'DivisionChief']);
        foreach (['hr.gatepass.view', 'hr.gatepass.approve'] as $name) {
            $role->permissions()->syncWithoutDetaching(
                Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id
            );
        }
        $this->chief->roles()->attach($role);

        $division = Division::create([
            'division_name' => 'Test Division', 'acronym' => 'TD',
            'division_chief_id' => $this->chief->id, 'status' => 'active',
        ]);
        $this->chief->update(['division_id' => $division->id]);
        $this->employee = User::factory()->create(['division_id' => $division->id, 'badge_id' => '41002']);
    }

    private function gatePass(User $owner, string $status = 'Pending'): GatePass
    {
        return GatePass::create([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $owner->badge_id,
            'gatepass_type' => 'Official Business', 'gatepass_timeout' => '08:00', 'gatepass_timein' => '17:00',
            'gatepass_date' => now()->addDay()->toDateString(), 'destination' => 'DepEd Caraga', 'purpose' => 'Submit report',
            'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '', 'time_consumed' => '',
            'status' => $status,
        ]);
    }

    public function test_chief_approves_a_pending_gate_pass_of_their_division(): void
    {
        $gp = $this->gatePass($this->employee);

        $this->actingAs($this->chief)->post("/inbox/gate_passes/{$gp->id}/approve")
            ->assertSessionHas('success', 'Gate pass approved.')
            ->assertSessionHasNoErrors();

        // QMS 4.10: the Division Chief's approval is final.
        $this->assertSame('Approved', DB::table('gatepass')->where('id', $gp->id)->value('status'));
    }

    public function test_chief_cannot_approve_their_own_gate_pass_and_is_told_so(): void
    {
        $gp = $this->gatePass($this->chief);

        $this->actingAs($this->chief)->post("/inbox/gate_passes/{$gp->id}/approve")
            ->assertSessionHasErrors('message')
            ->assertSessionMissing('success');

        $this->assertSame('Pending', DB::table('gatepass')->where('id', $gp->id)->value('status'));
    }

    public function test_decline_of_own_gate_pass_is_not_reported_as_declined(): void
    {
        $gp = $this->gatePass($this->chief);

        $this->actingAs($this->chief)->post("/inbox/gate_passes/{$gp->id}/decline", ['reason' => 'No'])
            ->assertSessionHasErrors('message')
            ->assertSessionMissing('success');

        $this->assertSame('Pending', DB::table('gatepass')->where('id', $gp->id)->value('status'));
    }

    /** The real Approve/Decline email buttons must carry the signed link intact. */
    public function test_gate_pass_email_buttons_carry_the_signed_link_unbroken(): void
    {
        $gp = $this->gatePass($this->employee);
        $row = GatePass::query()
            ->leftJoin('users', DB::raw('CAST(users.badge_id AS CHAR)'), '=', DB::raw('CAST(gatepass.badgeNumber AS CHAR)'))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $gp->id)->first();
        $approve = 'https://mis.test/hr/gatepass/'.$gp->id.'/approve/'.$this->chief->id.'?expires=1795131941&signature=abc123';

        $html = (new GatePassCreatedMail($row, $approve, $approve, 'Chief'))->render();

        $this->assertStringNotContainsString('&amp;amp;', $html);
        preg_match_all('/<a href="([^"]*approve[^"]*)"/', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $href) {
            $this->assertSame($approve, html_entity_decode($href, ENT_QUOTES));
        }
    }
}
