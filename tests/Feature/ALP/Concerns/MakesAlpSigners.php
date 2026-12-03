<?php

namespace Tests\Feature\ALP\Concerns;

use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** A closed or running club with the three people who sign its certificates and anecdotal reports. */
trait MakesAlpSigners
{
    protected SchoolYear $sy;
    protected User $adviser;
    protected User $coordinator;
    protected User $cidChief;
    protected AlpProgramCycle $cycle;

    protected function makeClub(string $status): void
    {
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-06', 'end_date' => '2027-05-10', 'is_current' => true, 'status' => 'active']);
        $this->adviser = $this->user(['alp.view', 'alp.advise']);
        $this->coordinator = $this->user(['alp.view']);
        $this->cidChief = $this->user([]);
        $this->cidChief->roles()->attach(Role::firstOrCreate(['name' => 'CID Chief'])->id);
        $program = AlpProgram::create(['code' => 'ALP-CHESS', 'name' => 'Chess Club', 'status' => 'active']);
        $this->cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => $status,
            'adviser_id' => $this->adviser->id, 'coordinator_id' => $this->coordinator->id]);
    }

    private function user(array $permissions): User
    {
        $role = Role::create(['name' => 'Chain'.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id);
        }
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => Hash::make('123456')])->save();
        $user->roles()->attach($role->id);

        return $user;
    }

    protected function member(string $lastname, string $status = 'active', array $student = []): AlpMembership
    {
        $id = (int) DB::table('students')->insertGetId($student + ['lastname' => $lastname, 'firstname' => 'Ana']);

        return $this->cycle->memberships()->create(['student_id' => $id, 'school_year_id' => $this->sy->id, 'status' => $status]);
    }
}
