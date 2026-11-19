<?php

namespace Tests\Feature\ResidenceHall;

use App\Models\ResidenceHall\RhRoom;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoomRulesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $u;
    }

    private function payload(array $over = []): array
    {
        return array_merge(['residence_hall' => 'BRH', 'room_number' => '4', 'capacity' => 4, 'floor' => '', 'description' => '', 'status' => 'active'], $over);
    }

    private function store(array $over = [])
    {
        return $this->actingAs($this->admin())->post(route('rh.rooms.store'), $this->payload($over));
    }

    public function test_a_duplicate_room_in_the_same_hall_is_a_validation_error_not_a_500(): void
    {
        $this->store()->assertSessionHasNoErrors();

        $this->store()->assertSessionHasErrors(['room_number' => 'Room 4 already exists in BRH.']);
        $this->assertSame(1, RhRoom::count());
    }

    public function test_the_same_number_in_the_other_hall_is_allowed(): void
    {
        $this->store();
        $this->store(['residence_hall' => 'GRH'])->assertSessionHasNoErrors();

        $this->assertSame(2, RhRoom::count());
    }

    public function test_trailing_spaces_and_leading_zeros_are_the_same_room(): void
    {
        $this->store();

        $this->store(['room_number' => '4 '])->assertSessionHasErrors('room_number');
        $this->store(['room_number' => '04'])->assertSessionHasErrors('room_number');
        $this->assertSame(1, RhRoom::count());
    }

    public function test_numeric_room_numbers_are_stored_without_leading_zeros(): void
    {
        $this->store(['room_number' => ' 007 ']);

        $this->assertSame('7', RhRoom::first()->room_number);
    }

    public function test_an_existing_zero_padded_room_blocks_the_plain_number(): void
    {
        RhRoom::create(['residence_hall' => 'BRH', 'room_number' => '04', 'capacity' => 4, 'status' => 'active']);

        $this->store()->assertSessionHasErrors('room_number');
    }

    public function test_renaming_a_room_to_another_rooms_number_is_blocked_but_keeping_its_own_is_fine(): void
    {
        $a = RhRoom::create(['residence_hall' => 'BRH', 'room_number' => '1', 'capacity' => 4, 'status' => 'active']);
        RhRoom::create(['residence_hall' => 'BRH', 'room_number' => '2', 'capacity' => 4, 'status' => 'active']);
        $this->actingAs($admin = $this->admin());
        $body = ['room_number' => '2', 'capacity' => 4, 'floor' => '', 'description' => '', 'status' => 'active'];

        $this->put(route('rh.rooms.update', $a), $body)->assertSessionHasErrors('room_number');
        $this->put(route('rh.rooms.update', $a), array_merge($body, ['room_number' => '01']))->assertSessionHasNoErrors();
        $this->assertSame('1', $a->fresh()->room_number);
    }

    public function test_floor_zero_is_still_rejected_with_a_clear_message(): void
    {
        $this->store(['floor' => 0])->assertSessionHasErrors(['floor' => 'Floors start at 1 (ground floor is floor 1).']);
    }
}
