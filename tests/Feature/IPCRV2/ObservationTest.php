<?php

namespace Tests\Feature\IPCRV2;

use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Observation;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2TrailService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ObservationTest extends TestCase
{
    use RefreshDatabase;

    private User $chief;
    private User $employee;
    private IpcrV2Record $record;
    private IpcrV2CoreItem $item;
    private IPCRRatingPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10');
        $this->period = IPCRRatingPeriod::create([
            'label' => 'Jan–Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-06-30',
        ]);

        $view = Permission::firstOrCreate(['name' => 'ipcr.v2.view'], ['module' => 'IPCR V2', 'description' => 'x'])->id;
        $upd = Permission::firstOrCreate(['name' => 'ipcr.v2.update'], ['module' => 'IPCR V2', 'description' => 'x'])->id;

        $this->chief = $this->userWithRole('DivisionChief', [$view]);
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $this->chief->id]);
        $this->chief->update(['division_id' => $div->id]);
        $this->employee = $this->userWithRole('Faculty', [$view, $upd], ['division_id' => $div->id]);

        $this->record = IpcrV2Record::create([
            'user_id' => $this->employee->id, 'rating_period_id' => $this->period->id,
            'status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED, 'target_approved_at' => '2026-01-20 09:00:00',
        ]);
        $this->item = IpcrV2CoreItem::create(['ipcr_v2_id' => $this->record->id, 'label' => 'Teach', 'weight_percent' => 50]);
    }

    private function userWithRole(string $role, array $permIds, array $attrs = []): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $r->permissions()->syncWithoutDetaching($permIds);
        $u = User::factory()->create($attrs);
        $u->roles()->attach($r->id);

        return $u;
    }

    private function note(array $over = []): array
    {
        return array_merge(['body' => 'Late with the Q1 SIMs', 'observed_on' => '2026-03-05', 'item_key' => 'core:' . $this->item->id], $over);
    }

    public function test_supervisor_keeps_a_private_note_and_nobody_else_can_write_one(): void
    {
        $this->actingAs($this->chief)->post(route('ipcr-v2-observations.store', $this->record->id), $this->note())->assertSessionHasNoErrors();
        $o = IpcrV2Observation::firstOrFail();
        $this->assertFalse($o->shared_with_ratee);
        $this->assertSame($this->item->id, $o->ipcr_v2_core_item_id);

        $this->actingAs($this->employee)->post(route('ipcr-v2-observations.store', $this->record->id), $this->note())->assertForbidden();
        $outsider = $this->userWithRole('Faculty', []);
        $this->actingAs($outsider)->post(route('ipcr-v2-observations.store', $this->record->id), $this->note())->assertForbidden();
    }

    public function test_private_notes_are_visible_to_their_author_only_and_shared_ones_to_everyone_in_scope(): void
    {
        IpcrV2Observation::create(['ipcr_v2_id' => $this->record->id, 'ipcr_v2_core_item_id' => $this->item->id, 'observed_on' => '2026-03-01', 'body' => 'PRIVATE', 'created_by' => $this->chief->id]);
        IpcrV2Observation::create(['ipcr_v2_id' => $this->record->id, 'ipcr_v2_core_item_id' => $this->item->id, 'observed_on' => '2026-03-02', 'body' => 'SHARED', 'shared_with_ratee' => true, 'created_by' => $this->chief->id]);

        $trail = app(IpcrV2TrailService::class);
        $bodies = fn (User $u) => collect($trail->forRecord($this->record->fresh(), $u)['items'][0]['observations'])->pluck('body')->sort()->values()->all();

        $this->assertSame(['PRIVATE', 'SHARED'], $bodies($this->chief));
        $this->assertSame(['SHARED'], $bodies($this->employee));
        $this->assertSame(['SHARED'], $bodies(User::factory()->create()));
    }

    public function test_the_employee_sees_only_shared_notes_on_the_by_target_board(): void
    {
        IpcrV2Observation::create(['ipcr_v2_id' => $this->record->id, 'ipcr_v2_core_item_id' => $this->item->id, 'observed_on' => '2026-03-01', 'body' => 'PRIVATE NOTE', 'created_by' => $this->chief->id]);
        IpcrV2Observation::create(['ipcr_v2_id' => $this->record->id, 'ipcr_v2_core_item_id' => $this->item->id, 'observed_on' => '2026-03-02', 'body' => 'SHARED NOTE', 'shared_with_ratee' => true, 'created_by' => $this->chief->id]);

        $response = $this->actingAs($this->employee)->get(route('my-accomplishments.index'));

        $response->assertOk();
        $this->assertStringContainsString('SHARED NOTE', $response->getContent());
        $this->assertStringNotContainsString('PRIVATE NOTE', $response->getContent());
    }

    public function test_only_the_author_edits_or_removes_a_note(): void
    {
        $o = IpcrV2Observation::create(['ipcr_v2_id' => $this->record->id, 'observed_on' => '2026-03-01', 'body' => 'mine', 'created_by' => $this->chief->id]);
        $admin = $this->userWithRole('Administrator', []);

        $this->actingAs($admin)->put(route('ipcr-v2-observations.update', $o->id), $this->note(['item_key' => null]))->assertForbidden();
        $this->actingAs($admin)->delete(route('ipcr-v2-observations.destroy', $o->id))->assertForbidden();

        $this->actingAs($this->chief)->put(route('ipcr-v2-observations.update', $o->id), $this->note(['body' => 'edited', 'item_key' => null, 'shared_with_ratee' => true]))->assertSessionHasNoErrors();
        $this->assertSame('edited', $o->fresh()->body);
        $this->assertTrue($o->fresh()->shared_with_ratee);

        $this->actingAs($this->chief)->delete(route('ipcr-v2-observations.destroy', $o->id));
        $this->assertDatabaseMissing('ipcr_v2_observations', ['id' => $o->id]);
    }

    public function test_a_note_cannot_point_at_another_employees_target(): void
    {
        $foreign = IpcrV2CoreItem::create([
            'ipcr_v2_id' => IpcrV2Record::create(['user_id' => User::factory()->create()->id, 'rating_period_id' => $this->period->id])->id,
            'label' => 'Other', 'weight_percent' => 10,
        ]);

        $this->actingAs($this->chief)->post(route('ipcr-v2-observations.store', $this->record->id), $this->note(['item_key' => 'core:' . $foreign->id]))->assertSessionHasErrors('item_key');
    }

    public function test_finalized_records_take_no_new_notes(): void
    {
        $this->record->update(['status' => IpcrV2WorkflowService::STATUS_DIRECTOR_SIGNED]);

        $this->actingAs($this->chief)->post(route('ipcr-v2-observations.store', $this->record->id), $this->note())->assertForbidden();
    }

    public function test_coaching_can_be_logged_against_a_target_through_the_monitoring_route(): void
    {
        $payload = ['activity_type' => 'coaching', 'mechanism' => 'one_on_one', 'meeting_date' => '2026-03-04', 'item_key' => 'core:' . $this->item->id, 'remarks' => 'Reviewed SIM plan'];

        $this->actingAs($this->chief)->post(route('ipcr-v2-monitoring.coaching.store', $this->record->id), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ipcr_v2_coaching_sessions', ['ipcr_v2_id' => $this->record->id, 'ipcr_v2_core_item_id' => $this->item->id]);

        $trail = app(IpcrV2TrailService::class)->forRecord($this->record->fresh(), $this->chief);
        $this->assertCount(1, $trail['items'][0]['coaching']);
        $this->assertCount(0, $trail['general']['coaching']);

        // General session (no target) lands in "general".
        $this->actingAs($this->chief)->post(route('ipcr-v2-monitoring.coaching.store', $this->record->id), array_merge($payload, ['item_key' => null]));
        $this->assertCount(1, app(IpcrV2TrailService::class)->forRecord($this->record->fresh(), $this->chief)['general']['coaching']);
    }

    public function test_coaching_rejects_foreign_targets_and_non_supervisors(): void
    {
        $payload = ['activity_type' => 'monitoring', 'mechanism' => 'group', 'meeting_date' => '2026-03-04'];

        $this->actingAs($this->employee)->post(route('ipcr-v2-monitoring.coaching.store', $this->record->id), $payload)->assertForbidden();

        $foreign = IpcrV2CoreItem::create([
            'ipcr_v2_id' => IpcrV2Record::create(['user_id' => User::factory()->create()->id, 'rating_period_id' => $this->period->id])->id,
            'label' => 'Other', 'weight_percent' => 10,
        ]);
        $this->actingAs($this->chief)->post(route('ipcr-v2-monitoring.coaching.store', $this->record->id), $payload + ['item_key' => 'core:' . $foreign->id])->assertSessionHasErrors('item_key');

        $admin = $this->userWithRole('Administrator', []);
        $this->actingAs($admin)->post(route('ipcr-v2-monitoring.coaching.store', $this->record->id), $payload)->assertSessionHasNoErrors();
    }

    public function test_rating_screens_receive_the_trail(): void
    {
        IpcrV2Observation::create(['ipcr_v2_id' => $this->record->id, 'ipcr_v2_core_item_id' => $this->item->id, 'observed_on' => '2026-03-02', 'body' => 'SHARED', 'shared_with_ratee' => true, 'created_by' => $this->chief->id]);
        $this->record->update(['status' => IpcrV2WorkflowService::STATUS_FOR_RATING]);

        // Division Chief rating screen (needs ipcr.v2.approve)
        $approve = Permission::firstOrCreate(['name' => 'ipcr.v2.approve'], ['module' => 'IPCR V2', 'description' => 'x']);
        $this->chief->roles->first()->permissions()->syncWithoutDetaching([$approve->id]);
        $this->actingAs($this->chief->fresh())->get(route('division-chief-ipcr-v2.show', $this->record->id))
            ->assertOk()->assertInertia(fn ($page) => $page->has('trail.items', 1)->where('trail.items.0.observations.0.body', 'SHARED'));

        // Unit head screen
        $head = $this->userWithRole('Faculty', [Permission::where('name', 'ipcr.v2.view')->value('id')]);
        $office = \App\Models\Office::create(['name' => 'Math Unit', 'unit_head' => $head->id]);
        $this->employee->update(['office_id' => $office->id]);
        $this->actingAs($head)->get(route('my-unit-ipcr-v2.show', $this->record->id))
            ->assertOk()->assertInertia(fn ($page) => $page->has('trail.items', 1));

        // Administrator screen
        $admin = $this->userWithRole('Administrator', []);
        $this->actingAs($admin)->get(route('admin-ipcr-v2.show', $this->record->id))
            ->assertOk()->assertInertia(fn ($page) => $page->has('trail.items', 1));
    }

    public function test_trail_carries_the_latest_supervisor_flag_per_target(): void
    {
        $this->actingAs($this->employee)->post(route('ipcr-v2-progress.store', $this->record->id), ['cycle_key' => '2026-02', 'narrative' => 'February report narrative.']);
        $report = \App\Models\IPCRV2\IpcrV2ProgressReport::firstOrFail();
        $this->actingAs($this->chief)->post(route('ipcr-v2-progress.review', $report->id), [
            'action' => 'acknowledge', 'flags' => [['item_type' => 'core', 'item_id' => $this->item->id, 'flag' => 'at_risk', 'comment' => 'Slipping']],
        ]);

        $item = app(IpcrV2TrailService::class)->forRecord($this->record->fresh(), $this->chief)['items'][0];

        $this->assertSame('at_risk', $item['flag']['flag']);
        $this->assertSame('Slipping', $item['flag']['comment']);
    }
}
