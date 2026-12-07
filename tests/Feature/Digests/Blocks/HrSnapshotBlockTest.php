<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\HR\DtrSubmission;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\Digest\Blocks\HrSnapshotBlock;

class HrSnapshotBlockTest extends BlockTestCase
{
    public function test_returns_null_when_user_has_no_credits_or_submissions(): void
    {
        $this->assertNull((new HrSnapshotBlock())->build(User::factory()->create(), $this->period(), 'weekly'));
    }

    public function test_reports_leave_balance_and_latest_dtr_status(): void
    {
        $user = User::factory()->create();
        $vl = LeaveType::create(['code' => 'VL', 'name' => 'Vacation Leave', 'days_per_year' => 15]);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $vl->id, 'year' => now()->year,
            'earned' => 15, 'carried_over' => 2, 'used' => 4, 'forfeited' => 0, 'monetized' => 0]);
        DtrSubmission::create(['user_id' => $user->id, 'group' => 'teaching', 'date_from' => '2026-11-16', 'date_to' => '2026-11-30', 'status' => 'approved']);

        $data = (new HrSnapshotBlock())->build($user, $this->period(), 'weekly');

        $this->assertSame('Vacation Leave: 13 days', $data['leave_balance_note']);
        $this->assertSame('Approved · 16 Nov – 30 Nov 2026', $data['dtr_status']);
        $this->assertSame(route('hr.leave.index'), $data['cta_url']);
    }

    public function test_never_contains_leave_reason(): void
    {
        $user = User::factory()->create();
        $vl = LeaveType::create(['code' => 'VL', 'name' => 'Vacation Leave', 'days_per_year' => 15]);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $vl->id, 'year' => now()->year, 'earned' => 5]);

        $data = (new HrSnapshotBlock())->build($user, $this->period(), 'weekly');

        $this->assertEqualsCanonicalizing(['leave_balance_note', 'dtr_status', 'cta_url'], array_keys($data));
        $this->assertStringNotContainsString('reason', strtolower(json_encode($data)));
    }
}
