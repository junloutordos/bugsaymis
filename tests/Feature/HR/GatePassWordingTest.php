<?php

namespace Tests\Feature\HR;

use App\Mail\GatePassStatusMail;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;


class GatePassWordingTest extends TestCase
{
    use RefreshDatabase;

    private function pass(string $status, ?int $unitHeadId = null): GatePass
    {
        $owner = User::factory()->create(['badge_id' => (string) random_int(100000, 999999)]);

        return GatePass::create([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $owner->badge_id, 'gatepass_type' => 'Personal',
            'gatepass_timeout' => '08:00', 'gatepass_timein' => '12:00', 'gatepass_date' => now()->addDay()->toDateString(),
            'destination' => 'Bank', 'purpose' => 'Errand', 'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '',
            'time_consumed' => '', 'status' => $status, 'unit_head_id' => $unitHeadId, 'form_rev' => 'rev2',
        ]);
    }

    public function test_campus_director_notice_does_not_claim_a_division_chief_approved_it(): void
    {
        $gp = $this->pass('Division Approved');
        $mail = new GatePassStatusMail($gp, 'Division Approved', null, 'Division Chief', 'https://x.test/a', 'https://x.test/d', 'Director');

        $this->assertStringStartsWith('Gate Pass for Campus Director Approval', $mail->build()->subject);
        $this->assertStringNotContainsString('approved by the Division Chief', $mail->render());
        $this->assertStringContainsString('Campus Director', $mail->render());
    }

    public function test_a_division_chief_link_on_a_pass_still_with_the_unit_head_says_not_waiting_for_you(): void
    {
        $chief = User::factory()->create();
        $division = Division::create(['division_name' => 'D', 'acronym' => 'TD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $gp = $this->pass('Unit Head Pending', User::factory()->create()->id);
        User::where('badge_id', $gp->badgeNumber)->update(['division_id' => $division->id]);

        $this->actingAs($chief)->get(URL::signedRoute('gatepass.approve', ['id' => $gp->id, 'chief' => $chief->id]))
            ->assertOk()
            ->assertSee('not waiting for your approval')
            ->assertDontSee('Office of the Campus Director');
    }
}
