<?php

namespace Tests\Feature\Approvals;

use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The condensed per-tab summary behind the sign-in approval reminder modal. */
class ApprovalReminderSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $admin;
    }

    private function pendingVehicle(User $requester, string $filedAt): VehicleRequest
    {
        $r = VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending']);
        $r->forceFill(['created_at' => $filedAt])->saveQuietly();

        return $r;
    }

    public function test_summary_is_null_when_nothing_is_pending(): void
    {
        $this->assertNull((new ApprovalInboxService($this->admin()))->reminderSummary());
    }

    public function test_summary_counts_tabs_total_and_oldest(): void
    {
        $requester = User::factory()->create();
        $this->pendingVehicle($requester, '2026-11-19 08:00:00');
        $this->pendingVehicle($requester, '2026-11-23 08:00:00');

        $s = (new ApprovalInboxService($this->admin()))->reminderSummary();

        $this->assertSame(2, $s['total']);
        $this->assertCount(1, $s['tabs']);
        $this->assertSame('vehicle_requests', $s['tabs'][0]['type']);
        $this->assertSame(2, $s['tabs'][0]['count']);
        $this->assertSame(0, $s['tabs'][0]['overdue']);
        $this->assertStringStartsWith('2026-11-19', $s['tabs'][0]['oldest_at']);
        $this->assertStringStartsWith('2026-11-19', $s['oldest_at']);
    }

    public function test_overdue_and_oldest_roll_up_across_tabs_and_skip_bad_dates(): void
    {
        $svc = new class($this->admin()) extends ApprovalInboxService {
            public function getPendingItems(): array
            {
                return [
                    ['type' => 'a', 'label' => 'A', 'count' => 2, 'items' => [
                        ['filed_at' => '2026-11-20T00:00:00.000000Z', 'overdue' => true],
                        ['filed_at' => 'not a date', 'overdue' => false],
                    ]],
                    ['type' => 'b', 'label' => 'B', 'count' => 1, 'items' => [
                        ['filed_at' => '2026-11-10T00:00:00.000000Z', 'overdue' => true],
                    ]],
                ];
            }
        };

        $s = $svc->reminderSummary();

        $this->assertSame(3, $s['total']);
        $this->assertSame(2, $s['overdue']);
        $this->assertSame(1, $s['tabs'][0]['overdue']);
        $this->assertStringStartsWith('2026-11-20', $s['tabs'][0]['oldest_at']);
        $this->assertStringStartsWith('2026-11-10', $s['oldest_at']);
        $this->assertSame(['a', 'b'], array_column($s['tabs'], 'type'));
    }
}
