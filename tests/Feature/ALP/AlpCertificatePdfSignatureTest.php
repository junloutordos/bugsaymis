<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Student;
use App\Services\ALP\AlpPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Smoke test for the completion certificate PDF after wiring in
 * signatureImages/verifyQrSvg (AlpPdfService::certificate()) — no prior test
 * covered this PDF at all, so this only guards against a render-time crash
 * (undefined variable, blade syntax error), not the signature content itself.
 *
 * Calls AlpPdfService directly rather than the HTTP route/controller: the
 * controller also uploads the rendered bytes to S3 on first render
 * (AlpFileService::storeBytes), which needs real AWS config this test
 * environment doesn't have — an existing, unrelated gap, not something this
 * change introduces.
 */
class AlpCertificatePdfSignatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_completion_certificate_renders_with_no_signatures_on_file(): void
    {
        $sy = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Chess Club', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'closed']);
        $student = Student::forceCreate(['firstname' => 'Juan', 'lastname' => 'Cruz', 'pisaysystemID' => 'PS000000099']);
        $membership = AlpMembership::create([
            'alp_program_cycle_id' => $cycle->id, 'school_year_id' => $sy->id, 'student_id' => $student->id, 'status' => 'completed',
        ]);

        $bytes = app(AlpPdfService::class)->certificate($membership);

        $this->assertNotEmpty($bytes);
        $this->assertStringStartsWith('%PDF', $bytes);
    }
}
