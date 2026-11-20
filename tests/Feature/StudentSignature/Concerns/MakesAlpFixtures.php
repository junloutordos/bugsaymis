<?php

namespace Tests\Feature\StudentSignature\Concerns;

use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Student;

trait MakesAlpFixtures
{
    protected function alpCycle(string $programName = 'Robotics Club', string $status = 'accredited'): AlpProgramCycle
    {
        $sy = SchoolYear::where('is_current', true)->first() ?? SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => $programName, 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => $status]);
    }

    protected function alpMember(AlpProgramCycle $cycle, Student $student, string $status = 'active'): AlpMembership
    {
        return AlpMembership::create([
            'alp_program_cycle_id' => $cycle->id,
            'school_year_id' => $cycle->school_year_id,
            'student_id' => $student->id,
            'status' => $status,
            'joined_at' => '2026-08-03',
        ]);
    }
}
