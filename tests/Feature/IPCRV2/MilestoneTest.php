<?php

namespace Tests\Feature\IPCRV2;

use App\Models\Accomplishment;
use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Milestone;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2MonitoringService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MilestoneTest extends TestCase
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

    private function employee(): User
    {
        $role = Role::firstOrCreate(['name' => 'Faculty']);
        $role->permissions()->syncWithoutDetaching(
            collect(['ipcr.v2.view', 'ipcr.v2.update'])->map(fn ($n) => Permission::firstOrCreate(['name' => $n], ['module' => 'IPCR V2', 'description' => 'x'])->id)->all()
        );
        $u = User::factory()->create();
        $u->roles()->attach($role->id);

        return $u;
    }

    /** @return array{0: IpcrV2Record, 1: IpcrV2CoreItem} */
    private function itemFor(User $u, string $status = IpcrV2WorkflowService::STATUS_TARGETS_APPROVED): array
    {
        $record = IpcrV2Record::create(['user_id' => $u->id, 'rating_period_id' => $this->period->id, 'status' => $status]);

        return [$record, IpcrV2CoreItem::create(['ipcr_v2_id' => $record->id, 'label' => 'Teach', 'weight_percent' => 50])];
    }

    public function test_owner_adds_a_milestone(): void
    {
        $u = $this->employee();
        [, $item] = $this->itemFor($u);

        $this->actingAs($u)->post(route('ipcr-v2-milestones.store'), [
            'item_type' => 'core', 'item_id' => $item->id, 'title' => 'Submit Q1 SIMs', 'due_date' => '2026-03-31', 'quantity' => 4,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('ipcr_v2_milestones', ['ipcr_v2_core_item_id' => $item->id, 'title' => 'Submit Q1 SIMs', 'status' => 'not_started']);
    }

    public function test_someone_else_cannot_add_or_change_milestones(): void
    {
        $owner = $this->employee();
        [, $item] = $this->itemFor($owner);
        $m = IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'x', 'due_date' => '2026-03-31']);
        $other = $this->employee();

        $this->actingAs($other)->post(route('ipcr-v2-milestones.store'), [
            'item_type' => 'core', 'item_id' => $item->id, 'title' => 'x', 'due_date' => '2026-03-31',
        ])->assertForbidden();
        $this->actingAs($other)->put(route('ipcr-v2-milestones.update', $m->id), ['status' => 'done'])->assertForbidden();
        $this->actingAs($other)->delete(route('ipcr-v2-milestones.destroy', $m->id))->assertForbidden();
    }

    public function test_due_date_must_fall_inside_the_rating_period(): void
    {
        $u = $this->employee();
        [, $item] = $this->itemFor($u);

        $this->actingAs($u)->post(route('ipcr-v2-milestones.store'), [
            'item_type' => 'core', 'item_id' => $item->id, 'title' => 'x', 'due_date' => '2026-12-31',
        ])->assertSessionHasErrors('due_date');
    }

    public function test_finalized_record_is_read_only(): void
    {
        $u = $this->employee();
        [, $item] = $this->itemFor($u, IpcrV2WorkflowService::STATUS_DIRECTOR_SIGNED);

        $this->actingAs($u)->post(route('ipcr-v2-milestones.store'), [
            'item_type' => 'core', 'item_id' => $item->id, 'title' => 'x', 'due_date' => '2026-03-31',
        ])->assertForbidden();
    }

    public function test_marking_done_stamps_completion_and_undoing_clears_it(): void
    {
        $u = $this->employee();
        [, $item] = $this->itemFor($u);
        $m = IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'x', 'due_date' => '2026-03-31']);

        $this->actingAs($u)->put(route('ipcr-v2-milestones.update', $m->id), ['status' => 'done']);
        $this->assertNotNull($m->fresh()->completed_at);

        $this->actingAs($u)->put(route('ipcr-v2-milestones.update', $m->id), ['status' => 'in_progress']);
        $this->assertNull($m->fresh()->completed_at);
    }

    public function test_diary_entry_can_carry_quantity_and_a_milestone_of_its_own_item(): void
    {
        $u = $this->employee();
        [, $item] = $this->itemFor($u);
        $m = IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'x', 'due_date' => '2026-03-31']);

        $this->actingAs($u)->post(route('my-accomplishments.store'), [
            'ipcr_v2_core_item_id' => $item->id, 'milestone_id' => $m->id, 'quantity' => 3,
            'accomplishment_date' => '2026-02-20', 'description' => 'Finished three SIMs',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('accomplishments', ['user_id' => $u->id, 'milestone_id' => $m->id, 'quantity' => 3]);
    }

    public function test_diary_entry_rejects_a_milestone_of_another_item_or_without_a_link(): void
    {
        $u = $this->employee();
        [$record, $item] = $this->itemFor($u);
        $otherItem = IpcrV2CoreItem::create(['ipcr_v2_id' => $record->id, 'label' => 'Other', 'weight_percent' => 50]);
        $foreign = IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $otherItem->id, 'title' => 'y', 'due_date' => '2026-03-31']);

        $this->actingAs($u)->post(route('my-accomplishments.store'), [
            'ipcr_v2_core_item_id' => $item->id, 'milestone_id' => $foreign->id,
            'accomplishment_date' => '2026-02-20', 'description' => 'x',
        ])->assertSessionHasErrors('milestone_id');

        $this->actingAs($u)->post(route('my-accomplishments.store'), [
            'milestone_id' => $foreign->id, 'accomplishment_date' => '2026-02-20', 'description' => 'x',
        ])->assertSessionHasErrors('milestone_id');
    }

    public function test_removing_a_milestone_keeps_the_diary_entry(): void
    {
        $u = $this->employee();
        [, $item] = $this->itemFor($u);
        $m = IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'x', 'due_date' => '2026-03-31']);
        $a = Accomplishment::create(['user_id' => $u->id, 'ipcr_v2_core_item_id' => $item->id, 'milestone_id' => $m->id, 'accomplishment_date' => '2026-02-20', 'description' => 'kept']);

        $this->actingAs($u)->delete(route('ipcr-v2-milestones.destroy', $m->id));

        $this->assertNull($a->fresh()->milestone_id);
        $this->assertDatabaseHas('accomplishments', ['id' => $a->id, 'description' => 'kept']);
    }

    public function test_overdue_milestones_raise_the_monitoring_attention_level(): void
    {
        $chief = User::factory()->create();
        Role::firstOrCreate(['name' => 'DivisionChief']);
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $chief->id]);
        $emp = User::factory()->create(['division_id' => $div->id]);
        [, $item] = $this->itemFor($emp);
        // Recent entry so the entry-recency rules stay quiet.
        Accomplishment::create(['user_id' => $emp->id, 'ipcr_v2_core_item_id' => $item->id, 'accomplishment_date' => '2026-02-28', 'description' => 'x']);

        $svc = app(IpcrV2MonitoringService::class);
        $run = fn () => $svc->rows($chief, ['period_id' => $this->period->id])->first();

        IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'late', 'due_date' => '2026-02-25']);
        $row = $run();
        $this->assertSame('watch', $row['attention']);
        $this->assertSame(1, $row['milestones_overdue']);

        // Three late ones, oldest 28 days: still only a watch.
        IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'later', 'due_date' => '2026-02-01']);
        IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'latest', 'due_date' => '2026-02-02']);
        $this->assertSame('watch', $run()['attention']);

        // One clearly stuck for over 30 days is high.
        IpcrV2Milestone::create(['ipcr_v2_core_item_id' => $item->id, 'title' => 'stuck', 'due_date' => '2026-01-20']);
        $this->assertSame('high', $run()['attention']);

        IpcrV2Milestone::query()->update(['status' => 'done']);
        $row = $run();
        $this->assertSame('ok', $row['attention']);
        $this->assertSame(4, $row['milestones_done']);
    }
}
