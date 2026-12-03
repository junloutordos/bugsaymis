<?php

namespace Tests\Feature\Security;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Clinic records are health data: only clinic staff and the person concerned may reach them. */
class ClinicRecordAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addColumnsMissingFromMigrations();
        Mail::fake();
        $this->withoutVite();
    }

    /** The live consultations table has these; no migration in this schema creates them. */
    private function addColumnsMissingFromMigrations(): void
    {
        $columns = ['requestor_id' => 'unsignedBigInteger', 'requestor_type' => 'string', 'student_id' => 'integer',
            'consultation_type' => 'string', 'schedule_id' => 'unsignedBigInteger', 'scheduled_at' => 'timestamp'];
        $missing = array_filter($columns, fn ($name) => ! Schema::hasColumn('consultations', $name), ARRAY_FILTER_USE_KEY);
        if ($missing === []) {
            return;
        }
        DB::commit();
        Schema::table('consultations', function (Blueprint $table) use ($missing) {
            foreach ($missing as $name => $type) {
                $table->{$type}($name)->nullable();
            }
        });
        DB::beginTransaction();
    }

    private function holder(string $permission): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'Clinic '.$permission]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $permission], ['module' => 'Health'])->id);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function record(?int $requestorId, string $type): int
    {
        return DB::table('consultations')->insertGetId(['requestor_id' => $requestorId, 'requestor_type' => $type,
            'reason' => 'Headache', 'notes' => 'NURSENOTE', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_an_unrelated_employee_cannot_print_a_clinic_record(): void
    {
        $id = $this->record(User::factory()->create()->id, 'employee');
        $this->actingAs(User::factory()->create())->get("/consultations/{$id}/print")->assertForbidden();
    }

    public function test_the_person_concerned_and_clinic_staff_can_print(): void
    {
        $owner = User::factory()->create();
        $id = $this->record($owner->id, 'employee');
        $this->actingAs($owner)->get("/consultations/{$id}/print")->assertOk();
        $this->actingAs($this->holder('health.manage'))->get("/consultations/{$id}/print")->assertOk();
        $this->actingAs($this->holder('health.view'))->get("/consultations/{$id}/print")->assertOk();
    }

    public function test_a_student_record_is_not_the_employees_just_because_the_numbers_match(): void
    {
        $employee = User::factory()->create();
        $id = $this->record($employee->id, 'student');
        $this->actingAs($employee)->get("/consultations/{$id}/print")->assertForbidden();

        $listed = $this->actingAs($employee)->get('/consultations')->assertOk()->viewData('page')['props']['consultations'];
        $this->assertStringNotContainsString('NURSENOTE', json_encode($listed));
    }

    public function test_an_employee_can_only_file_as_themselves(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($employee)->post('/consultations', ['reason' => 'x', 'requestor_id' => $other->id, 'requestor_type' => 'employee']);
        $this->actingAs($employee)->post('/consultations', ['reason' => 'y', 'requestor_type' => 'student', 'requestor' => '13-2026-001']);

        $this->assertSame(2, DB::table('consultations')->where('requestor_id', $employee->id)->where('requestor_type', 'employee')->count());
        $this->assertSame(0, DB::table('consultations')->where('requestor_id', $other->id)->count());
    }

    public function test_clinic_staff_can_still_file_for_someone_else(): void
    {
        $other = User::factory()->create();
        $this->actingAs($this->holder('health.manage'))->post('/consultations', ['reason' => 'x', 'requestor_id' => $other->id, 'requestor_type' => 'employee']);
        $this->assertSame(1, DB::table('consultations')->where('requestor_id', $other->id)->count());
    }

    public function test_the_new_student_page_is_for_those_who_manage_students(): void
    {
        $this->actingAs(User::factory()->create())->get('/students/create')->assertForbidden();
    }
}
