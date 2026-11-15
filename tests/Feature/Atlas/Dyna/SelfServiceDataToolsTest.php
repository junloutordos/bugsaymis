<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\GetMyApprovalsTool;
use App\Services\Atlas\Dyna\Tools\GetMyDtrSummaryTool;
use App\Services\Atlas\Dyna\Tools\GetMyIpcrStatusTool;
use App\Services\Atlas\Dyna\Tools\GetMyRequestsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Atlas\Dyna\Concerns\AssertsJsonSafeToolResult;
use Tests\TestCase;

class SelfServiceDataToolsTest extends TestCase
{
    use AssertsJsonSafeToolResult;
    use RefreshDatabase;

    private function dtr(User $u, string $date, string $status, int $late = 0, int $under = 0): void
    {
        DB::table('dtr_records')->insert(['user_id' => $u->id, 'work_date' => $date, 'attendance_status' => $status, 'day_type' => 'regular', 'late_minutes' => $late, 'undertime_minutes' => $under, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_my_dtr_summary_counts_my_month_and_lists_the_days_with_problems(): void
    {
        $this->travelTo(Carbon::parse('2026-11-20 10:00', 'Asia/Manila'));
        $me = User::factory()->create();
        $other = User::factory()->create();
        $this->dtr($me, '2026-11-02', 'present');
        $this->dtr($me, '2026-11-03', 'present', 15, 0);
        $this->dtr($me, '2026-11-04', 'present', 0, 30);
        $this->dtr($me, '2026-11-05', 'absent');
        $this->dtr($me, '2026-11-06', 'on_leave');
        $this->dtr($me, '2026-11-25', 'absent'); // a future placeholder must not count as an absence
        $this->dtr($other, '2026-11-02', 'absent', 99, 99);

        $out = app(GetMyDtrSummaryTool::class)->execute($me, ['month' => '2026-11']);

        $this->assertNoNonScalarLeaves($out);
        $this->assertSame('November 2026', $out['month']);
        $this->assertSame(3, $out['days_present']);
        $this->assertSame(1, $out['days_absent']);
        $this->assertSame(1, $out['days_on_leave']);
        $this->assertSame(15, $out['late_minutes']);
        $this->assertSame(30, $out['undertime_minutes']);

        $cards = collect($out['ui']);
        $this->assertSame('metrics', $cards->firstWhere('type', 'metrics')['type']);
        $problemDays = array_column($cards->firstWhere('type', 'table')['rows'], 'date');
        $this->assertEqualsCanonicalizing(['2026-11-03', '2026-11-04', '2026-11-05'], $problemDays);
    }

    public function test_my_dtr_summary_rejects_a_bad_month_and_handles_no_records(): void
    {
        $me = User::factory()->create();
        $tool = app(GetMyDtrSummaryTool::class);

        $this->assertArrayHasKey('error', $tool->execute($me, ['month' => 'november']));
        $this->assertStringContainsString('No DTR records', $tool->execute($me, ['month' => '2026-01'])['note']);
    }

    public function test_my_approvals_lists_what_waits_for_me(): void
    {
        $me = User::factory()->create();
        $this->app->bind(ApprovalInboxService::class, fn () => new class {
            public function getPendingItems(): array
            {
                return [
                    ['type' => 'leave', 'label' => 'Leave Applications', 'count' => 2, 'items' => [
                        ['id' => 1, 'reference_no' => 'LV-1', 'requester_name' => 'Cruz, Ana', 'filed_at' => '2026-11-10T01:00:00Z', 'status' => 'Pending HR', 'summary' => 'Vacation Leave, 2 days', 'sections' => [['big' => 'payload']]],
                        ['id' => 2, 'reference_no' => 'LV-2', 'requester_name' => 'Reyes, Ben', 'filed_at' => '2026-11-11T01:00:00Z', 'status' => 'Pending HR', 'summary' => 'Sick Leave, 1 day', 'sections' => []],
                    ]],
                    ['type' => 'it_job_requests', 'label' => 'IT Job Requests', 'count' => 1, 'items' => [
                        ['id' => 3, 'reference_no' => '2026-11-0001', 'requester_name' => 'Dela Cruz, Juan', 'filed_at' => '2026-11-12T01:00:00Z', 'status' => 'Pending OCD Approval', 'summary' => 'CCTV Review', 'sections' => []],
                    ]],
                ];
            }
        });

        $out = app(GetMyApprovalsTool::class)->execute($me, []);

        $this->assertNoNonScalarLeaves($out);
        $this->assertSame(3, $out['total_waiting']);
        $this->assertEquals(['Leave Applications' => 2, 'IT Job Requests' => 1], $out['by_type']);
        $table = collect($out['ui'])->firstWhere('type', 'table');
        $this->assertCount(3, $table['rows']);
        $this->assertSame('LV-1', $table['rows'][0]['reference']);
        $this->assertArrayNotHasKey('sections', $table['rows'][0], 'item detail payloads stay out of the card');
    }

    public function test_my_approvals_says_so_when_nothing_waits(): void
    {
        $this->app->bind(ApprovalInboxService::class, fn () => new class { public function getPendingItems(): array { return []; } });

        $out = app(GetMyApprovalsTool::class)->execute(User::factory()->create(), []);

        $this->assertSame(0, $out['total_waiting']);
        $this->assertArrayNotHasKey('ui', $out);
    }

    public function test_my_requests_gathers_my_requests_from_every_request_type_and_nobody_elses(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        DB::table('messengerial_requests')->insert(['user_id' => $me->id, 'purpose' => 'Deliver documents', 'reference_no' => 'MSG-1', 'status' => 'Pending', 'created_at' => '2026-11-10 08:00:00', 'updated_at' => now()]);
        DB::table('facility_requests')->insert(['requestor_id' => $me->id, 'activity' => 'Faculty meeting', 'reference_no' => 'FAC-1', 'status' => 'Approved', 'created_at' => '2026-11-12 08:00:00', 'updated_at' => now()]);
        DB::table('vehicle_requests')->insert(['requestor_id' => $me->id, 'purpose' => 'Field trip', 'status' => 'Pending Division Chief Approval', 'created_at' => '2026-11-11 08:00:00', 'updated_at' => now()]);
        DB::table('messengerial_requests')->insert(['user_id' => $other->id, 'purpose' => 'Not mine', 'reference_no' => 'MSG-9', 'status' => 'Pending', 'created_at' => now(), 'updated_at' => now()]);

        $out = app(GetMyRequestsTool::class)->execute($me, []);

        $this->assertNoNonScalarLeaves($out);
        $rows = $out['ui'][0]['rows'];
        $this->assertSame(['Facility', 'Vehicle', 'Messengerial'], array_column($rows, 'type'), 'newest first across all types');
        $this->assertNotContains('MSG-9', array_column($rows, 'reference'));
        $this->assertSame(3, $out['total']);
    }

    public function test_my_ipcr_status_lists_my_ipcrs_with_ratings(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        DB::table('employee_ipcrs')->insert(['user_id' => $me->id, 'rating_period' => 'Jan-Jun 2026', 'title' => 'IPCR Jan-Jun 2026', 'status' => 'Approved by PMT', 'final_numeric_rating' => 4.52, 'final_adjectival_rating' => 'Very Satisfactory', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employee_ipcrs')->insert(['user_id' => $other->id, 'rating_period' => 'Jan-Jun 2026', 'title' => 'Not mine', 'status' => 'New Target', 'created_at' => now(), 'updated_at' => now()]);

        $out = app(GetMyIpcrStatusTool::class)->execute($me, []);

        $this->assertNoNonScalarLeaves($out);
        $rows = $out['ui'][0]['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('Approved by PMT', $rows[0]['status']);
        $this->assertSame('Very Satisfactory', $rows[0]['adjectival']);
    }

    public function test_all_the_self_service_tools_are_open_to_every_dyna_user(): void
    {
        $registry = app(DynaToolRegistry::class);
        $plain = User::factory()->create();

        foreach (['get_my_dtr_summary', 'get_my_approvals', 'get_my_requests', 'get_my_ipcr_status'] as $tool) {
            $this->assertTrue($registry->allows($plain, $tool), $tool);
        }
    }
}
