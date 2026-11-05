<?php

namespace Tests\Feature\IPCRV2;

use App\Models\Accomplishment;
use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2MonitoringService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    private IPCRRatingPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-01');
        $this->period = IPCRRatingPeriod::create([
            'label' => 'Jan–Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-06-30',
        ]);
    }

    private function viewer(string $role = 'Faculty', array $attrs = []): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'ipcr.v2.view'], ['module' => 'IPCR V2', 'description' => 'x'])->id]);
        $u = User::factory()->create($attrs);
        $u->roles()->attach($r->id);

        return $u;
    }

    private function record(User $employee, string $status = IpcrV2WorkflowService::STATUS_TARGETS_APPROVED): IpcrV2Record
    {
        return IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $this->period->id, 'status' => $status]);
    }

    private function coreItem(IpcrV2Record $record): IpcrV2CoreItem
    {
        return IpcrV2CoreItem::create(['ipcr_v2_id' => $record->id, 'label' => 'Teach', 'weight_percent' => 50]);
    }

    public function test_division_chief_sees_only_their_division(): void
    {
        $chief = $this->viewer('DivisionChief');
        $mine = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);
        $other = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD']);

        $inDivision = User::factory()->create(['division_id' => $mine->id]);
        $outside = User::factory()->create(['division_id' => $other->id]);
        $this->record($inDivision);
        $this->record($outside);

        $response = $this->actingAs($chief)->get(route('ipcr-v2-monitoring.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('IPCRV2/Monitoring/Index')
            ->where('rows.total', 1)->where('rows.data.0.user_id', $inDivision->id)->where('campusWide', false));
    }

    public function test_unit_head_sees_members_of_the_offices_they_head(): void
    {
        $head = $this->viewer();
        $office = Office::create(['name' => 'Math Unit', 'unit_head' => $head->id]);
        $member = User::factory()->create(['office_id' => $office->id]);
        $stranger = User::factory()->create();
        $this->record($member);
        $this->record($stranger);

        $this->actingAs($head)->get(route('ipcr-v2-monitoring.index'))
            ->assertInertia(fn ($page) => $page->where('rows.total', 1)->where('rows.data.0.user_id', $member->id));
    }

    public function test_employee_with_no_ratees_sees_an_empty_list_and_cannot_open_a_record(): void
    {
        $nobody = $this->viewer();
        $record = $this->record(User::factory()->create());

        $this->actingAs($nobody)->get(route('ipcr-v2-monitoring.index'))
            ->assertOk()->assertInertia(fn ($page) => $page->where('rows.total', 0));
        $this->actingAs($nobody)->get(route('ipcr-v2-monitoring.show', $record->id))->assertForbidden();
    }

    public function test_hr_and_ocd_are_campus_wide(): void
    {
        $hr = $this->viewer('HR');
        $this->record(User::factory()->create());
        $this->record(User::factory()->create());

        $this->actingAs($hr)->get(route('ipcr-v2-monitoring.index'))
            ->assertInertia(fn ($page) => $page->where('rows.total', 2)->where('campusWide', true));
    }

    public function test_attention_levels_follow_entry_recency(): void
    {
        $svc = app(IpcrV2MonitoringService::class);
        $chief = $this->viewer('DivisionChief');
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);

        $silent = User::factory()->create(['division_id' => $div->id]);   // 33% elapsed, nothing logged -> high
        $active = User::factory()->create(['division_id' => $div->id]);   // logged yesterday -> ok
        $stale = User::factory()->create(['division_id' => $div->id]);    // last entry 30 days ago -> watch

        $recSilent = $this->record($silent);
        $this->coreItem($recSilent);
        $recActive = $this->record($active);
        $itemActive = $this->coreItem($recActive);
        $recStale = $this->record($stale);
        $itemStale = $this->coreItem($recStale);

        Accomplishment::create(['user_id' => $active->id, 'ipcr_v2_core_item_id' => $itemActive->id, 'accomplishment_date' => '2026-02-28', 'description' => 'did it']);
        Accomplishment::create(['user_id' => $stale->id, 'ipcr_v2_core_item_id' => $itemStale->id, 'accomplishment_date' => '2026-01-30', 'description' => 'old']);

        $rows = $svc->rows($chief, ['period_id' => $this->period->id])->keyBy('user_id');

        $this->assertSame('high', $rows[$silent->id]['attention']);
        $this->assertSame('ok', $rows[$active->id]['attention']);
        $this->assertSame('watch', $rows[$stale->id]['attention']);
        $this->assertSame(1, $rows[$active->id]['items_with_entries']);
        $this->assertSame(1, $svc->summarize($rows->values())['ok']);
        // Worst first.
        $this->assertSame($silent->id, $svc->rows($chief, ['period_id' => $this->period->id])->first()['user_id']);
    }

    public function test_unlinked_entries_are_counted_but_never_exposed(): void
    {
        $chief = $this->viewer('DivisionChief');
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);
        $employee = User::factory()->create(['division_id' => $div->id]);
        $record = $this->record($employee);
        $this->coreItem($record);
        Accomplishment::create(['user_id' => $employee->id, 'accomplishment_date' => '2026-02-10', 'description' => 'PRIVATE DIARY NOTE']);

        $response = $this->actingAs($chief)->get(route('ipcr-v2-monitoring.show', $record->id));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('progress.unlinked_entries', 1));
        $this->assertStringNotContainsString('PRIVATE DIARY NOTE', $response->getContent());
    }

    public function test_elapsed_time_counts_from_when_the_employee_could_have_started(): void
    {
        // Period Jan–Jun, today 2026-04-15 (≈54% in).
        Carbon::setTestNow('2026-04-15');
        $chief = $this->viewer('DivisionChief');
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);
        $svc = app(IpcrV2MonitoringService::class);

        // Approved 3 days ago with nothing logged yet: not an alarm.
        $late = User::factory()->create(['division_id' => $div->id]);
        $rec = $this->record($late);
        $rec->update(['target_approved_at' => '2026-04-12']);
        $this->coreItem($rec);
        $row = $svc->rows($chief, ['period_id' => $this->period->id])->firstWhere('user_id', $late->id);
        $this->assertSame('ok', $row['attention']);

        // Same employee, but approved long ago: now the silence is a problem.
        $rec->update(['target_approved_at' => '2026-01-10']);
        $row = $svc->rows($chief, ['period_id' => $this->period->id])->firstWhere('user_id', $late->id);
        $this->assertSame('high', $row['attention']);

        // Targets still pending, but monitoring only went live this month: not yet an alarm.
        $rec->update(['status' => IpcrV2WorkflowService::STATUS_FOR_REVIEW, 'target_approved_at' => null]);
        $this->period->update(['progress_reports_start' => '2026-04-01']);
        $row = $svc->rows($chief, ['period_id' => $this->period->id])->firstWhere('user_id', $late->id);
        $this->assertSame('ok', $row['attention']);

        // Without the go-live date the same record is flagged.
        $this->period->update(['progress_reports_start' => null]);
        $row = $svc->rows($chief, ['period_id' => $this->period->id])->firstWhere('user_id', $late->id);
        $this->assertSame('high', $row['attention']);
    }

    public function test_trail_page_exposes_only_an_explicit_payload(): void
    {
        $chief = $this->viewer('DivisionChief');
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);
        $employee = User::factory()->create(['division_id' => $div->id, 'email' => 'secret.person@example.test']);
        $record = $this->record($employee);
        $record->update(['director_signature' => 'data:image/png;base64,SIGNATUREBLOB', 'remarks' => 'internal remark']);
        $this->coreItem($record);

        $response = $this->actingAs($chief)->get(route('ipcr-v2-monitoring.show', $record->id));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('ipcr.user', fn ($u) => $u->hasAll(['formatted_name', 'position'])->etc())
            ->missing('ipcr.user.email')->missing('ipcr.user.pds')->missing('ipcr.director_signature'));
        foreach (['secret.person@example.test', 'SIGNATUREBLOB', 'signature_snapshot', 'internal remark'] as $needle) {
            $this->assertStringNotContainsString($needle, $response->getContent());
        }
    }

    public function test_pre_approval_records_are_flagged_when_the_period_is_well_underway(): void
    {
        Carbon::setTestNow('2026-04-15'); // ~54% elapsed
        $chief = $this->viewer('DivisionChief');
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);
        $employee = User::factory()->create(['division_id' => $div->id]);
        $this->record($employee, IpcrV2WorkflowService::STATUS_FOR_REVIEW);

        $row = app(IpcrV2MonitoringService::class)->rows($chief, ['period_id' => $this->period->id])->first();

        $this->assertSame('high', $row['attention']);
    }
}
