<?php

namespace Tests\Feature\ITJobRequests;

use App\Mail\OCDITJRApprovalMail;
use App\Models\ITJobRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * dc_approval_date is a plain `date` column (a string on the model), and both OCD views called ->format() on it, so
 * the OCD approval email failed every time (216 failed jobs since July) and the decline form crashed.
 */
class OcdApprovalViewsTest extends TestCase
{
    use RefreshDatabase;

    private function itjr(?string $dcDate): ITJobRequest
    {
        $u = User::factory()->create();

        return ITJobRequest::create([
            'itjr_no' => '20261210-0001', 'user_id' => $u->id, 'category' => 'Technical Assistance on Events', 'title' => 'Event support',
            'description' => 'Projector and sound', 'status' => 'Pending OCD Approval', 'divisionchief_id' => $u->id, 'assignedto' => null,
            'dc_approval_date' => $dcDate,
        ])->fresh();
    }

    public function test_the_ocd_approval_email_renders_with_the_division_chiefs_approval_date(): void
    {
        $html = (new OCDITJRApprovalMail($this->itjr('2026-12-01'), 'https://example.test/a', 'https://example.test/d'))->render();

        $this->assertStringContainsString('December 1, 2026', $html);
    }

    public function test_the_ocd_approval_email_renders_without_a_date(): void
    {
        $html = (new OCDITJRApprovalMail($this->itjr(null), 'https://example.test/a', 'https://example.test/d'))->render();

        $this->assertStringContainsString('DC Approved On', $html);
    }

    public function test_the_ocd_decline_form_renders(): void
    {
        $itjr = $this->itjr('2026-12-01');
        $ocd = User::factory()->create();

        $url = URL::signedRoute('it-job-requests.ocd.decline', ['jobRequest' => $itjr->id, 'ocd' => $ocd->id], now()->addDay());

        $this->actingAs($ocd)->get($url)->assertOk()->assertSee('December 1, 2026');
    }
}
