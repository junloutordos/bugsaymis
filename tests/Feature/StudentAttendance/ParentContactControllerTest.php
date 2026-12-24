<?php

namespace Tests\Feature\StudentAttendance;

use App\Models\Permission;
use App\Models\Role;
use App\Models\StudentAttendance\ParentContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParentContactControllerTest extends TestCase
{
    use RefreshDatabase;

    private function staffUser(array $permissions = ['students.attendance.view', 'students.parents.manage']): User
    {
        $role = Role::create(['name' => 'Front Desk '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'StudentAttendance', 'description' => $name]));
        }

        $user = User::factory()->create(['account_type' => 'employee']);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_staff_can_list_parent_contacts(): void
    {
        ParentContact::create(['name' => 'Juan Dela Cruz', 'email' => 'juan@example.com']);

        $response = $this->actingAs($this->staffUser())->get(route('student-attendance.parents.index'));

        $response->assertOk();
    }

    public function test_staff_can_create_a_front_desk_parent_contact_without_login_credentials(): void
    {
        $response = $this->actingAs($this->staffUser())->post(route('student-attendance.parents.store'), [
            'name'         => 'Juan Dela Cruz',
            'email'        => 'juan@example.com',
            'mobile_phone' => '09171234567',
            'notify_email' => true,
            'notify_push'  => false,
            'notify_sms'   => false,
        ]);

        $response->assertRedirect();

        $contact = ParentContact::where('email', 'juan@example.com')->first();
        $this->assertNotNull($contact);
        $this->assertNull($contact->password);
        $this->assertNull($contact->user_id);
    }

    public function test_viewing_gate_attendance_is_not_enough_to_change_a_parent_contact(): void
    {
        $contact = ParentContact::create(['name' => 'Juan Dela Cruz', 'email' => 'juan@example.com']);
        $viewer = $this->staffUser(['students.attendance.view']);
        $payload = ['name' => 'X', 'email' => 'taken-over@example.com', 'notify_email' => true, 'notify_push' => false, 'notify_sms' => false];

        $this->actingAs($viewer)->get(route('student-attendance.parents.index'))->assertOk();
        $this->actingAs($viewer)->post(route('student-attendance.parents.store'), $payload)->assertForbidden();
        $this->actingAs($viewer)->put(route('student-attendance.parents.update', $contact), $payload)->assertForbidden();
        $this->actingAs($viewer)->delete(route('student-attendance.parents.destroy', $contact))->assertForbidden();
        $this->assertSame('juan@example.com', $contact->fresh()->email);
    }
}
