<?php

namespace Tests\Feature;

use App\Models\ICTEquipment;
use App\Models\ICTPMSHistory;
use App\Models\PMS;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PmsAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Room $room;
    private PMS $pms;
    private ICTEquipment $a;
    private ICTEquipment $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 09:00:00');

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->room = Room::create(['name' => 'Admin Office', 'code' => 'ADM']);
        $this->pms = PMS::create([
            'title' => 'ADM PMS', 'frequency' => 'Bi-Annual', 'status' => 'Pending',
            'room_id' => $this->room->id, 'office_area' => 'ADM',
        ]);
        $this->pms->dates()->create(['schedule_date' => '2026-09-15']);
        $this->pms->dates()->create(['schedule_date' => '2027-03-15']);
        $this->a = $this->equipment('Monitor A');
        $this->b = $this->equipment('Printer B');
        $this->pms->equipments()->attach([$this->a->id, $this->b->id]);
    }

    private function equipment(string $name): ICTEquipment
    {
        return ICTEquipment::create([
            'category' => 'Monitor', 'description' => $name, 'serial_no' => $name,
            'status' => 'Good Working', 'room_id' => $this->room->id,
        ]);
    }

    private function mark(array $data)
    {
        return $this->actingAs($this->admin)->post(route('ict-pms.marks.store', $this->pms->id), $data + [
            'equipment_ids' => [$this->a->id], 'scheduled_date' => '2026-09-15', 'outcome' => 'done',
        ]);
    }

    private function remove(array $data = [])
    {
        return $this->actingAs($this->admin)->post(route('ict-pms.equipment.remove', $this->pms->id), $data + [
            'equipment_ids' => [$this->a->id], 'reason' => 'transferred',
        ]);
    }

    private function dateStatus(string $date): string
    {
        return $this->pms->dates()->whereDate('schedule_date', $date)->value('status');
    }

    public function test_marking_done_records_the_scheduled_and_actual_dates(): void
    {
        $this->mark(['actual_date' => '2026-10-02'])->assertSessionHasNoErrors();

        $row = ICTPMSHistory::sole();
        $this->assertSame('PMS', $row->type);
        $this->assertSame('2026-09-15', $row->scheduled_date->format('Y-m-d'));
        $this->assertSame('2026-10-02', $row->pms_date->format('Y-m-d'));
    }

    public function test_remarking_a_cell_keeps_one_live_record(): void
    {
        $this->mark([]);
        $this->mark(['outcome' => 'not_attended', 'reason' => 'damaged'])->assertSessionHasNoErrors();

        $row = ICTPMSHistory::sole();
        $this->assertSame(['Not Attended', 'damaged'], [$row->type, $row->reason]);
    }

    public function test_not_attended_needs_a_reason_and_other_needs_remarks(): void
    {
        $this->mark(['outcome' => 'not_attended'])->assertSessionHasErrors('reason');
        $this->mark(['outcome' => 'not_attended', 'reason' => 'other'])->assertSessionHasErrors('remarks');
        $this->assertSame(0, ICTPMSHistory::count());
    }

    public function test_rejects_dates_off_the_schedule_and_equipment_from_elsewhere(): void
    {
        $this->mark(['scheduled_date' => '2026-10-15'])->assertSessionHasErrors('scheduled_date');
        $this->mark(['equipment_ids' => [$this->equipment('Stray')->id]])->assertSessionHasErrors('equipment_ids');
        $this->mark(['actual_date' => '2027-01-05'])->assertSessionHasErrors('actual_date');
    }

    public function test_a_date_is_done_only_when_every_active_item_is_marked(): void
    {
        $this->mark([]);
        $this->assertSame('pending', $this->dateStatus('2026-09-15'));

        $this->mark(['equipment_ids' => [$this->b->id], 'outcome' => 'not_attended', 'reason' => 'not_found']);
        $this->assertSame('done', $this->dateStatus('2026-09-15'));
        $this->assertSame('pending', $this->dateStatus('2027-03-15'));
    }

    public function test_undo_removes_the_mark_and_is_scoped_to_the_schedule(): void
    {
        $this->mark([]);
        $row = ICTPMSHistory::sole();
        $other = PMS::create(['title' => 'Other', 'frequency' => 'Annually', 'status' => 'Pending']);

        $this->actingAs($this->admin)->delete(route('ict-pms.marks.destroy', [$other->id, $row->id]))->assertNotFound();
        $this->actingAs($this->admin)->delete(route('ict-pms.marks.destroy', [$this->pms->id, $row->id]))->assertRedirect();
        $this->assertSame(0, ICTPMSHistory::count());
    }

    public function test_remove_keeps_history_and_restore_brings_it_back(): void
    {
        $this->mark([]);
        $this->remove(['remarks' => 'Moved to Registrar'])->assertSessionHasNoErrors();

        $this->assertSame([$this->b->id], $this->pms->equipments()->pluck('ict_equipments.id')->all());
        $this->assertSame(1, ICTPMSHistory::count());
        $this->assertDatabaseHas('ict_pms_equipment', [
            'equipment_id' => $this->a->id, 'removal_reason' => 'transferred', 'removed_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->post(route('ict-pms.equipment.restore', $this->pms->id), ['equipment_ids' => [$this->a->id]]);
        $this->assertSame(2, $this->pms->equipments()->count());
    }

    public function test_adding_a_removed_item_restores_it_without_a_duplicate_row(): void
    {
        $this->remove();
        $this->actingAs($this->admin)->post(route('ict-pms.assign-equipments', $this->pms->id), ['equipment_ids' => [$this->a->id]]);

        $this->assertSame(2, $this->pms->equipments()->count());
        $this->assertSame(2, $this->pms->allEquipments()->count());
    }

    public function test_inventory_changes_only_when_asked(): void
    {
        $lib = Room::create(['name' => 'Library', 'code' => 'LIB']);
        $this->mark(['outcome' => 'not_attended', 'reason' => 'damaged']);
        $this->assertSame('Good Working', $this->a->fresh()->status);

        $this->mark(['outcome' => 'not_attended', 'reason' => 'damaged', 'inventory_action' => 'for_repair']);
        $this->assertSame('For Repair', $this->a->fresh()->status);

        $this->remove(['inventory_action' => 'transfer'])->assertSessionHasErrors('room_id');
        $this->remove(['inventory_action' => 'transfer', 'room_id' => $lib->id]);
        $this->assertSame($lib->id, $this->a->fresh()->room_id);
    }

    public function test_agent_checks_are_not_counted_and_removed_items_are_sent(): void
    {
        ICTPMSHistory::create([
            'ict_pms_id' => $this->pms->id, 'equipment_id' => $this->b->id,
            'pms_date' => '2026-12-01', 'type' => 'Agent Check',
        ]);
        $this->mark([]);
        $this->remove();

        $this->actingAs($this->admin)->get(route('ict-pms.show-equipments', $this->pms->id))->assertInertia(fn (Assert $page) => $page
            ->has('equipments', 2)
            ->where('equipments.0.description', 'Monitor A')
            ->where('equipments.0.removed.reason', 'transferred')
            ->has('equipments.0.marks', 1)
            ->where('equipments.1.removed', null)
            ->has('equipments.1.marks', 0)
            ->where('can_manage', true));
    }

    public function test_editing_a_schedule_keeps_the_status_of_unchanged_dates(): void
    {
        $this->mark(['equipment_ids' => [$this->a->id, $this->b->id]]);

        $this->actingAs($this->admin)->put(route('ict-pms.update', $this->pms->id), [
            'title' => 'ADM PMS', 'frequency' => 'Bi-Annual', 'room_id' => $this->room->id, 'status' => 'Ongoing',
            'schedule_dates' => [['date' => '2026-09-15'], ['date' => '2027-04-01']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('done', $this->dateStatus('2026-09-15'));
        $this->assertSame(['2026-09-15', '2027-04-01'], $this->pms->dates()->orderBy('schedule_date')->get()->map(fn ($d) => $d->schedule_date->format('Y-m-d'))->all());
    }

    public function test_view_only_users_cannot_write(): void
    {
        $role = Role::firstOrCreate(['name' => 'IT Viewer']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'it.equipment.view'], ['module' => 'IT'])->id);
        $viewer = User::factory()->create();
        $viewer->roles()->attach($role->id);

        $this->actingAs($viewer)->post(route('ict-pms.marks.store', $this->pms->id), [])->assertForbidden();
        $this->actingAs($viewer)->post(route('ict-pms.equipment.remove', $this->pms->id), [])->assertForbidden();
        $this->actingAs($viewer)->get(route('ict-pms.show-equipments', $this->pms->id))
            ->assertInertia(fn (Assert $page) => $page->where('can_manage', false));
    }
}
