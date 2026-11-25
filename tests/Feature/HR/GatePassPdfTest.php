<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\User;
use App\Services\HR\GatePassPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GatePassPdfTest extends TestCase
{
    use RefreshDatabase;

    private function pass(array $overrides = [], ?User $owner = null): GatePass
    {
        $owner ??= User::factory()->create(['badge_id' => (string) random_int(100000, 999999), 'name' => 'Dela Cruz, Juan', 'position' => 'Teacher I']);

        return GatePass::create(array_merge([
            'controlno'          => 'GP-'.uniqid(),
            'badgeNumber'        => (int) $owner->badge_id,
            'gatepass_type'      => 'Official Business',
            'gatepass_timeout'   => '08:00',
            'gatepass_timein'    => '17:00',
            'gatepass_date'      => '2026-11-26',
            'destination'        => 'DepEd Caraga',
            'purpose'            => 'Submit report',
            'date_time_approved' => '',
            'actual_timeout'     => '',
            'actual_timein'      => '',
            'time_consumed'      => '',
            'status'             => 'Approved',
        ], $overrides));
    }

    public function test_pdf_endpoint_returns_pdf_inline(): void
    {
        $owner = User::factory()->create(['badge_id' => '62001']);
        $gp = $this->pass([], $owner);

        $response = $this->actingAs($owner)->get(route('gatepass.pdf', $gp->id));

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_old_print_route_redirects_to_pdf(): void
    {
        $gp = $this->pass();

        $this->actingAs(User::factory()->create())
            ->get(route('gatepass.print', $gp->id))
            ->assertRedirect(route('gatepass.pdf', $gp->id));
    }

    public function test_guests_cannot_open_the_pdf(): void
    {
        $gp = $this->pass();

        $this->get(route('gatepass.pdf', $gp->id))->assertRedirect();
    }

    public function test_missing_pass_is_404(): void
    {
        $this->actingAs(User::factory()->create())->get(route('gatepass.pdf', 999999))->assertNotFound();
    }

    public function test_form_revision_follows_the_stamp_not_the_pass_date(): void
    {
        $old = $this->pass(['gatepass_date' => '2026-12-01', 'form_rev' => null]);
        $new = $this->pass(['gatepass_date' => '2026-05-01', 'form_rev' => 'rev2']);

        $this->assertSame('rev1', GatePassPdfService::viewData($old->id)['form']['rev']);
        $this->assertSame('rev2', GatePassPdfService::viewData($new->id)['form']['rev']);
    }

    public function test_both_revisions_render_a_single_page_pdf(): void
    {
        foreach ([null, 'rev1', 'rev2'] as $date) {
            $gp = $this->pass(['form_rev' => $date]);
            $pdf = GatePassPdfService::render($gp->id);
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertSame(1, preg_match_all('/\/Type\s*\/Page[^s]/', $pdf), "form_rev '{$date}' should be one page");
        }
    }

    public function test_legacy_office_time_type_ticks_official_time(): void
    {
        $gp = $this->pass(['gatepass_type' => 'Office Time', 'form_rev' => 'rev2']);

        $this->assertSame('Official Time', GatePassPdfService::viewData($gp->id)['type']);
    }

    public function test_long_purpose_still_fits_one_page(): void
    {
        $gp = $this->pass(['purpose' => substr(str_repeat('Attend the regional coordination meeting and submit documents. ', 16), 0, 200), 'destination' => substr(str_repeat('DepEd Caraga Regional Office, Butuan City. ', 6), 0, 100)]);

        $pdf = GatePassPdfService::render($gp->id);

        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page[^s]/', $pdf));
    }

    public function test_view_data_exposes_unit_head_and_approver_blocks(): void
    {
        $gp = $this->pass();

        $data = GatePassPdfService::viewData($gp->id);

        $this->assertArrayHasKey('approver', $data);
        $this->assertArrayHasKey('unit_head', $data);
    }
}
