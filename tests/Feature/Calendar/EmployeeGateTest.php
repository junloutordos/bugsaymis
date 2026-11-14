<?php

namespace Tests\Feature\Calendar;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EmployeeGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth', 'employee'])->get('/_calendar_gate', fn () => 'ok');
    }

    public function test_employee_can_reach_gated_route(): void
    {
        $user = User::factory()->create(['account_type' => 'employee']);

        $this->actingAs($user)->get('/_calendar_gate')->assertOk();
    }

    public function test_student_account_is_forbidden(): void
    {
        $user = User::factory()->create(['account_type' => 'student']);

        $this->actingAs($user)->get('/_calendar_gate')->assertForbidden();
    }

    public function test_parent_role_is_forbidden(): void
    {
        $user = User::factory()->create(['account_type' => null]);
        $user->roles()->attach(Role::create(['name' => 'Parent'])->id);

        $this->actingAs($user)->get('/_calendar_gate')->assertForbidden();
    }

    public function test_null_account_type_without_roles_is_allowed(): void
    {
        $user = User::factory()->create(['account_type' => null]);

        $this->actingAs($user)->get('/_calendar_gate')->assertOk();
    }
}
