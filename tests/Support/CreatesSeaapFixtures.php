<?php

namespace Tests\Support;

use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Seaap\Period;
use App\Models\Seaap\Task;
use App\Models\User;
use App\Services\Seaap\PeriodService;
use App\Services\Seaap\StudentSeaapService;
use Illuminate\Support\Facades\DB;

trait CreatesSeaapFixtures
{
    protected function sy(): SchoolYear
    {
        return SchoolYear::firstOrCreate(['name' => '2026-2027'], [
            'start_date' => '2026-07-06', 'end_date' => '2027-05-10', 'is_current' => true, 'status' => 'active',
        ]);
    }

    protected function term(string $type = '1st_semester'): AcademicTerm
    {
        return AcademicTerm::firstOrCreate(
            ['school_year_id' => $this->sy()->id, 'term_type' => $type],
            ['name' => $type === '1st_semester' ? '1st Semester' : '2nd Semester', 'start_date' => '2026-07-06', 'end_date' => '2026-11-30', 'is_current' => $type === '1st_semester'],
        );
    }

    protected function staff(array $permissions = []): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $role = Role::create(['name' => 'Seaap'.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id);
        }
        $user->roles()->attach($role->id);

        return $user;
    }

    protected function club(string $name = 'Robotics', ?User $adviser = null): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.strtoupper(substr(md5($name), 0, 6)), 'name' => $name, 'status' => 'active']);

        return AlpProgramCycle::create([
            'alp_program_id' => $program->id, 'school_year_id' => $this->sy()->id, 'status' => 'accredited',
            'adviser_id' => ($adviser ?? $this->staff(['alp.view', 'alp.advise']))->id,
        ]);
    }

    protected function member(AlpProgramCycle $cycle, string $lastname = 'Reyes'): AlpMembership
    {
        $id = (int) DB::table('students')->insertGetId(['lastname' => $lastname, 'firstname' => 'Ana', 'pisaysystemID' => 'S'.substr(uniqid(), -7)]);

        return $cycle->memberships()->create(['student_id' => $id, 'school_year_id' => $this->sy()->id, 'status' => 'active']);
    }

    protected function period(string $type = '1st_semester', bool $campusOnly = false): Period
    {
        return app(PeriodService::class)->create([
            'academic_term_id' => $this->term($type)->id, 'name' => 'SEAAP '.$type, 'campus_only' => $campusOnly,
        ]);
    }

    protected function opened(): Period
    {
        return app(PeriodService::class)->open($this->period(), $this->staff());
    }

    /** All 20 items at $score. */
    protected function answers(int $score = 5): array
    {
        return array_fill_keys(array_keys(config('seaap.items')), $score);
    }

    protected function answer(Period $period, AlpMembership $membership, int $score = 5, string $strong = 'Patient', string $suggest = 'More hands-on'): Task
    {
        $task = Task::where('period_id', $period->id)->where('student_id', $membership->student_id)->firstOrFail();
        $service = app(StudentSeaapService::class);
        $service->acknowledge($task);
        $service->submit($task->fresh(), $this->answers($score), $strong, $suggest);

        return $task->fresh();
    }
}
