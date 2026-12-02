<?php

namespace Tests\Feature\Approvals;

use App\Models\FacilityRequest;
use App\Models\GatePass;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InboxDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $admin;
    }

    /** @return array<string, array> first item of each tab, keyed by type */
    private function firstItems(User $admin): array
    {
        return collect((new ApprovalInboxService($admin, personal: false))->getPendingItems())
            ->mapWithKeys(fn ($t) => [$t['type'] => $t['items'][0]])->all();
    }

    private function detail(array $item, string $label): ?string
    {
        return collect($item['details'])->firstWhere('label', $label)['value'] ?? null;
    }

    private function leave(User $u, array $overrides = []): LeaveApplication
    {
        $type = LeaveType::first() ?? LeaveType::create(['name' => 'Vacation Leave', 'code' => 'VL']);

        return LeaveApplication::create(array_merge([
            'user_id' => $u->id, 'leave_type_id' => $type->id, 'date_from' => '2026-12-03', 'date_to' => '2026-12-09',
            'dates' => ['2026-12-09', '2026-12-03', '2026-12-05'], 'days_applied' => 3, 'status' => 'pending',
        ], $overrides));
    }

    private function gatePass(User $u): GatePass
    {
        return GatePass::create(['controlno' => 'GP-1', 'gatepass_type' => 'Official Business', 'gatepass_timeout' => '08:00', 'gatepass_timein' => '10:00', 'badgeNumber' => $u->badge_id, 'gatepass_date' => '2026-12-10', 'purpose' => 'Bank', 'destination' => 'Butuan City', 'status' => 'Pending', 'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '', 'time_consumed' => '']);
    }

    public function test_leave_lists_non_consecutive_dates_and_schedules_on_the_first(): void
    {
        $admin = $this->admin();
        $this->leave(User::factory()->create());

        $item = $this->firstItems($admin)['leave_applications'];

        $this->assertSame('Dec 3, 2026, Dec 5, 2026, Dec 9, 2026', $this->detail($item, 'Leave dates'));
        $this->assertSame('2026-12-03', $item['scheduled_at']);
        $this->assertNull($this->detail($item, 'Pay'));
        $this->assertSame('3', $this->detail($item, 'Days'));
    }

    public function test_half_day_leave_reads_as_a_plain_number(): void
    {
        $admin = $this->admin();
        $this->leave(User::factory()->create(), ['dates' => ['2026-12-03'], 'days_applied' => 0.5]);

        $this->assertSame('0.5', $this->detail($this->firstItems($admin)['leave_applications'], 'Days'));
    }

    public function test_requests_carry_their_dates(): void
    {
        $admin = $this->admin();
        $u = User::factory()->create(['badge_id' => '9001']);
        $this->gatePass($u);
        VehicleRequest::factory()->create(['requestor_id' => $u->id, 'status' => 'Pending', 'date_needed' => '2026-12-11', 'date_needed_multiple' => null]);
        FacilityRequest::create(['requestor_id' => $u->id, 'activity' => 'A', 'status' => 'Pending', 'date_filed' => now(), 'date_start' => '2026-12-12', 'date_end' => '2026-12-14']);
        ServiceRequest::create(['requestor_id' => $u->id, 'service_type' => 'Photocopying', 'date_needed' => '2026-12-15', 'purposes' => 'T', 'status' => 'Pending']);

        $items = $this->firstItems($admin);

        $this->assertStringContainsString('Dec 10', $this->detail($items['gate_passes'], 'Date'));
        $this->assertSame('2026-12-10', $items['gate_passes']['scheduled_at']);
        $this->assertSame('Dec 11, 2026', $this->detail($items['vehicle_requests'], 'Travel date'));
        $this->assertSame('Dec 12 – 14, 2026', $this->detail($items['facility_requests'], 'Event date'));
        $this->assertSame('2026-12-12', $items['facility_requests']['scheduled_at']);
        $this->assertSame('Dec 15, 2026', $this->detail($items['service_requests'], 'Date needed'));

        foreach ($items as $type => $item) {
            $this->assertArrayHasKey('details', $item, $type);
            $this->assertArrayHasKey('scheduled_at', $item, $type);
        }
    }

    public function test_unreadable_gate_pass_date_stays_raw_without_error(): void
    {
        $admin = $this->admin();
        $u = User::factory()->create(['badge_id' => '9002']);
        $this->gatePass($u)->forceFill(['gatepass_date' => 'TBA'])->save();

        $item = $this->firstItems($admin)['gate_passes'] ?? null;

        $this->assertNotNull($item);
        $this->assertNull($item['scheduled_at']);
    }

    public function test_print_includes_details_but_not_sections(): void
    {
        $admin = $this->admin();
        $this->leave(User::factory()->create());

        $this->actingAs($admin)->get(route('approvals.print', ['scope' => 'all']))
            ->assertInertia(fn (Assert $p) => $p->has('tabs.0.items.0.details.0.value')->missing('tabs.0.items.0.sections'));
    }

    public function test_every_normaliser_declares_details(): void
    {
        $source = file_get_contents(app_path('Services/ApprovalInboxService.php'));

        // One 'details' and one 'scheduled_at' for each place an inbox item is built ('reference_no' marks one).
        $built = substr_count($source, "'reference_no' =>");
        $this->assertSame($built, substr_count($source, "'details' =>"));
        $this->assertSame($built, substr_count($source, "'scheduled_at' =>"));
    }
}
