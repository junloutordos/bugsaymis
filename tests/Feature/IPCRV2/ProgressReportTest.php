<?php

namespace Tests\Feature\IPCRV2;

use App\Models\Accomplishment;
use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2ProgressReport;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2MonitoringService;
use App\Services\IPCRV2\IpcrV2ProgressReportService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProgressReportTest extends TestCase
{
    use RefreshDatabase;

    private IPCRRatingPeriod $period;
    private User $chief;
    private User $employee;
    private IpcrV2Record $record;
    private IpcrV2CoreItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10');

        $this->period = IPCRRatingPeriod::create([
            'label' => 'Jan–Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-06-30',
        ]);

        $perms = collect(['ipcr.v2.view', 'ipcr.v2.update'])->map(fn ($n) => Permission::firstOrCreate(['name' => $n], ['module' => 'IPCR V2', 'description' => 'x'])->id);
        $role = Role::firstOrCreate(['name' => 'Faculty']);
        $role->permissions()->syncWithoutDetaching($perms->all());

        $this->chief = User::factory()->create();
        $this->chief->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief'])->id);
        $this->chief->roles->first()->permissions()->syncWithoutDetaching($perms->all());
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $this->chief->id]);

        $this->employee = User::factory()->create(['division_id' => $div->id]);
        $this->employee->roles()->attach($role->id);

        $this->record = IpcrV2Record::create([
            'user_id' => $this->employee->id, 'rating_period_id' => $this->period->id,
            'status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED, 'target_approved_at' => '2026-01-20 09:00:00',
        ]);
        $this->item = IpcrV2CoreItem::create(['ipcr_v2_id' => $this->record->id, 'label' => 'Teach', 'weight_percent' => 50]);
    }

    private function svc(): IpcrV2ProgressReportService
    {
        return app(IpcrV2ProgressReportService::class);
    }

    public function test_monthly_cycles_start_at_approval_and_age_into_overdue(): void
    {
        $cycles = $this->svc()->cycles($this->record)->keyBy('key');

        $this->assertSame(['2026-01', '2026-02', '2026-03'], $cycles->keys()->all());
        $this->assertSame('overdue', $cycles['2026-01']['state']);
        $this->assertSame('overdue', $cycles['2026-02']['state']);
        $this->assertSame('open', $cycles['2026-03']['state']);
    }

    public function test_cycles_that_ended_before_approval_are_not_owed(): void
    {
        $this->record->update(['target_approved_at' => '2026-03-05 09:00:00']);

        $this->assertSame(['2026-03'], $this->svc()->cycles($this->record->fresh())->pluck('key')->all());
    }

    public function test_cycles_before_the_go_live_date_are_not_owed(): void
    {
        $this->period->update(['progress_reports_start' => '2026-03-01']);

        $this->assertSame(['2026-03'], $this->svc()->cycles($this->record->fresh())->pluck('key')->all());
    }

    public function test_quarterly_and_off_cadences(): void
    {
        $this->period->update(['progress_cadence' => 'quarterly']);
        $q = $this->svc()->cycles($this->record->fresh());
        $this->assertSame(['2026-Q1'], $q->pluck('key')->all());
        $this->assertSame('Q1 2026', $q[0]['label']);

        $this->period->update(['progress_cadence' => 'off']);
        $this->assertTrue($this->svc()->cycles($this->record->fresh())->isEmpty());
    }

    public function test_employee_submits_with_a_snapshot_and_may_edit_until_reviewed(): void
    {
        Accomplishment::create(['user_id' => $this->employee->id, 'ipcr_v2_core_item_id' => $this->item->id, 'accomplishment_date' => '2026-03-02', 'description' => 'x', 'quantity' => 2]);

        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), [
            'cycle_key' => '2026-03', 'narrative' => 'Finished the first two SIMs.',
        ])->assertSessionHasNoErrors();

        $report = IpcrV2ProgressReport::firstOrFail();
        $this->assertSame('submitted', $report->status);
        $this->assertSame(1, $report->snapshot['totals']['entries']);
        $this->assertEquals(2.0, $report->snapshot['totals']['quantity']);

        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), [
            'cycle_key' => '2026-03', 'narrative' => 'Updated narrative for the month.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, IpcrV2ProgressReport::count());
        $this->assertSame('Updated narrative for the month.', $report->fresh()->narrative);
    }

    public function test_only_the_owner_can_submit_and_unknown_cycles_are_rejected(): void
    {
        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-03', 'narrative' => 'Not my report at all.'])->assertForbidden();
        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-09', 'narrative' => 'A cycle that does not exist.'])->assertSessionHasErrors('cycle_key');
        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-03', 'narrative' => 'short'])->assertSessionHasErrors('narrative');
    }

    public function test_supervisor_reviews_with_flags_and_reviewed_reports_are_locked(): void
    {
        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-03', 'narrative' => 'Progress is going well.']);
        $report = IpcrV2ProgressReport::firstOrFail();

        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.review', $report->id), [
            'action' => 'acknowledge', 'comment' => 'Thanks.',
            'flags' => [['item_type' => 'core', 'item_id' => $this->item->id, 'flag' => 'at_risk', 'comment' => 'Watch the deadline']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('reviewed', $report->fresh()->status);
        $this->assertDatabaseHas('ipcr_v2_progress_reviews', ['progress_report_id' => $report->id, 'ipcr_v2_core_item_id' => $this->item->id, 'flag' => 'at_risk']);

        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-03', 'narrative' => 'Trying to edit after review.'])->assertSessionHasErrors('cycle_key');
    }

    public function test_request_action_needs_a_comment_and_reopens_the_report_for_the_employee(): void
    {
        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-03', 'narrative' => 'Progress is going well.']);
        $report = IpcrV2ProgressReport::firstOrFail();

        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.review', $report->id), ['action' => 'request_action'])->assertSessionHasErrors('comment');

        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.review', $report->id), ['action' => 'request_action', 'comment' => 'Please attach proof.']);
        $this->assertSame('needs_action', $report->fresh()->status);

        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-03', 'narrative' => 'Proof attached in the diary.'])->assertSessionHasNoErrors();
        $this->assertSame('submitted', $report->fresh()->status);
    }

    public function test_only_the_immediate_supervisor_can_review_and_flags_must_belong_to_the_record(): void
    {
        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-03', 'narrative' => 'Progress is going well.']);
        $report = IpcrV2ProgressReport::firstOrFail();

        $outsider = User::factory()->create();
        $this->actingAs($outsider)->post(route('ipcr-v2-progress.review', $report->id), ['action' => 'acknowledge'])->assertForbidden();

        $foreign = IpcrV2CoreItem::create([
            'ipcr_v2_id' => IpcrV2Record::create(['user_id' => User::factory()->create()->id, 'rating_period_id' => $this->period->id])->id,
            'label' => 'Other', 'weight_percent' => 10,
        ]);
        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.review', $report->id), [
            'action' => 'acknowledge', 'flags' => [['item_type' => 'core', 'item_id' => $foreign->id, 'flag' => 'behind']],
        ])->assertSessionHasErrors('flags');
    }

    public function test_overdue_reports_and_behind_flags_drive_monitoring_attention(): void
    {
        // Recent entry so entry-recency stays quiet.
        Accomplishment::create(['user_id' => $this->employee->id, 'ipcr_v2_core_item_id' => $this->item->id, 'accomplishment_date' => '2026-03-08', 'description' => 'x']);
        $mon = app(IpcrV2MonitoringService::class);
        $row = fn () => $mon->rows($this->chief, ['period_id' => $this->period->id])->first();

        // Jan + Feb unreported -> 2 overdue -> high
        $this->assertSame('high', $row()['attention']);
        $this->assertSame(2, $row()['reports_overdue']);

        // Report both; Jan reviewed with a behind flag -> still high via the flag
        foreach (['2026-01', '2026-02'] as $key) {
            $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => $key, 'narrative' => 'Report for ' . $key . '.']);
        }
        $jan = IpcrV2ProgressReport::where('cycle_key', '2026-01')->firstOrFail();
        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.review', $jan->id), [
            'action' => 'acknowledge', 'flags' => [['item_type' => 'core', 'item_id' => $this->item->id, 'flag' => 'behind']],
        ]);
        $r = $row();
        $this->assertSame(0, $r['reports_overdue']);
        $this->assertSame(1, $r['reports_awaiting']);
        $this->assertSame('high', $r['attention']);
        $this->assertSame(1, $r['flags_behind']);

        // A later review on Feb marks it On track -> the latest flag wins -> ok
        $feb = IpcrV2ProgressReport::where('cycle_key', '2026-02')->firstOrFail();
        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.review', $feb->id), [
            'action' => 'acknowledge', 'flags' => [['item_type' => 'core', 'item_id' => $this->item->id, 'flag' => 'on_track']],
        ]);
        $this->assertSame('ok', $row()['attention']);
    }

    public function test_cadence_setting_validates_its_value(): void
    {
        // The route sits in the ipcr.view group and then the ipcr.admin group, like the rest of Rating Periods.
        $perms = collect(['ipcr.view', 'ipcr.admin'])->map(fn ($n) => Permission::firstOrCreate(['name' => $n], ['module' => 'IPCR', 'description' => 'x'])->id);
        $role = Role::firstOrCreate(['name' => 'PeriodAdmin']);
        $role->permissions()->syncWithoutDetaching($perms->all());
        $admin = User::factory()->create();
        $admin->roles()->attach($role->id);

        $this->actingAs($admin)->put(route('ipcr-rating-periods.setCadence', $this->period->id), ['progress_cadence' => 'weekly'])->assertSessionHasErrors('progress_cadence');
        $this->actingAs($admin)->put(route('ipcr-rating-periods.setCadence', $this->period->id), ['progress_cadence' => 'quarterly'])->assertSessionHasNoErrors();
        $this->assertSame('quarterly', $this->period->fresh()->progress_cadence);
    }
}
