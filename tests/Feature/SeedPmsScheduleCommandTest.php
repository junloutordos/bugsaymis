<?php

namespace Tests\Feature;

use App\Models\DigitalSignature;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\ICTEquipment;
use App\Models\PMS;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SeedPmsScheduleCommandTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function user(?string $pin = null): User
    {
        $u = User::factory()->create(['name' => 'Tordos, Junlou R.', 'status' => 'active']);
        if ($pin) {
            $u->forceFill(['signature_pin' => Hash::make($pin)])->save();
        }
        return $u;
    }

    private function room(string $code, string $name): Room
    {
        return Room::create(['code' => $code, 'name' => $name]);
    }

    private function unit(Room $room, string $category = 'CPU/System Unit', string $status = 'Good Working'): ICTEquipment
    {
        static $n = 0;
        return ICTEquipment::create([
            'category' => $category, 'serial_no' => 'SN' . (++$n), 'description' => 'unit',
            'status' => $status, 'room_id' => $room->id,
        ]);
    }

    private function setup_(): array
    {
        SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true]);
        $reg = $this->room('Registrar', "Registrar's Office");
        $hru = $this->room('HRU', 'Human Resource Unit');
        $lab = $this->room('Comlab1', 'Computer Laboratory Room 1');
        $repairOnly = $this->room('RO', 'Repair Only');
        foreach ([$reg, $reg, $hru] as $r) { $this->unit($r); }
        $this->unit($reg, 'Monitor');
        $this->unit($lab);
        $this->unit($repairOnly, 'CPU/System Unit', 'For Repair');
        $this->unit($hru, 'Printer'); // not a CPU/Monitor
        return [$reg, $hru, $lab, $repairOnly];
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->user();
        $this->setup_();

        $this->artisan('pms:seed-schedule')->assertSuccessful();

        $this->assertSame(0, PMS::count());
    }

    public function test_apply_creates_signed_weekday_schedules_skipping_labs_and_repair_units(): void
    {
        $user = $this->user('1234');
        [$reg, $hru, $lab, $ro] = $this->setup_();

        $this->artisan('pms:seed-schedule', ['--apply' => true])
            ->expectsQuestion('Signing PIN for Tordos, Junlou R.', '1234')
            ->assertSuccessful();

        $this->assertSame(2, PMS::count()); // Registrar + HRU only
        $this->assertSame(0, PMS::where('room_id', $lab->id)->count());
        $this->assertSame(0, PMS::where('room_id', $ro->id)->count());

        $p = PMS::where('room_id', $reg->id)->with('dates', 'equipments')->first();
        $this->assertSame($user->id, $p->created_by);
        $this->assertSame('pending', $p->approval_status);
        $this->assertSame(3, $p->equipments->count()); // 2 CPUs + 1 monitor
        $this->assertSame(2, $p->dates->count());
        $months = $p->dates->map(fn ($d) => Carbon::parse($d->schedule_date)->format('Y-m'))->sort()->values()->all();
        $this->assertSame(['2026-12', '2027-06'], $months);
        foreach ($p->dates as $d) {
            $this->assertFalse(Carbon::parse($d->schedule_date)->isWeekend());
        }
        $this->assertSame(2, DigitalSignature::where('signable_type', PMS::class)
            ->where('signer_id', $user->id)->count());
    }

    public function test_wrong_pin_writes_nothing(): void
    {
        $this->user('1234');
        $this->setup_();

        $this->artisan('pms:seed-schedule', ['--apply' => true])
            ->expectsQuestion('Signing PIN for Tordos, Junlou R.', '0000')
            ->assertFailed();

        $this->assertSame(0, PMS::count());
    }

    public function test_rerun_is_idempotent_and_tops_up_existing_room_schedules(): void
    {
        $this->user();
        [$reg] = $this->setup_();
        $existing = PMS::create([
            'title' => 'Registrar PMS', 'frequency' => 'Bi-Annual', 'room_id' => $reg->id, 'office_area' => 'Registrar',
            'school_year' => '2026-2027', 'status' => 'Pending', 'approval_status' => 'pending',
        ]);

        $this->artisan('pms:seed-schedule', ['--apply' => true])->assertSuccessful();
        $this->assertSame(2, PMS::count()); // existing Registrar + new HRU
        $this->assertSame(3, $existing->equipments()->count());

        $this->artisan('pms:seed-schedule', ['--apply' => true])->assertSuccessful();
        $this->assertSame(2, PMS::count());
    }
}
