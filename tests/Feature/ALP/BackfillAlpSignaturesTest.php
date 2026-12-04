<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackfillAlpSignaturesTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function fixtures(): array
    {
        $sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-07-01', 'end_date' => '2026-06-30',
            'is_current' => false, 'status' => 'archived',
        ]);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Debate Club', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'closed']);
        $registrar = User::factory()->create(['name' => 'Registrar Historical']);
        $approver = User::factory()->create(['name' => 'DSA Chief Historical']);

        $membership = AlpMembership::create(['alp_program_cycle_id' => $cycle->id, 'school_year_id' => $sy->id, 'student_id' => 1]);
        $officer = AlpOfficer::create([
            'alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id, 'position' => 'President',
            'registrar_status' => 'certified', 'certified_by' => $registrar->id, 'certified_at' => now()->subMonths(2),
        ]);
        $activity = $cycle->activities()->create([
            'title' => 'Debate Tryouts', 'activity_type' => 'regular', 'start_date' => '2025-09-01', 'end_date' => '2025-09-01',
            'learning_outcomes' => 'x', 'target_participants' => 'x', 'venue' => 'Room 1', 'risk_level' => 'low',
            'risk_data' => ['hazards' => []], 'status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()->subMonths(2),
        ]);
        $report = AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'adviser_evaluation', 'period' => 'Year-end',
            'data' => ['narrative' => 'x'], 'status' => 'approved', 'reviewed_by' => $approver->id, 'approved_at' => now()->subMonths(2),
        ]);

        return compact('cycle', 'officer', 'activity', 'report', 'registrar', 'approver');
    }

    public function test_dry_run_creates_nothing(): void
    {
        ['officer' => $officer, 'activity' => $activity, 'report' => $report] = $this->fixtures();

        $this->artisan('alp:backfill-signatures', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame(0, DigitalSignature::where('signable_type', AlpOfficer::class)->where('signable_id', $officer->id)->count());
        $this->assertSame(0, DigitalSignature::where('signable_type', AlpActivity::class)->where('signable_id', $activity->id)->count());
        $this->assertSame(0, DigitalSignature::where('signable_type', AlpReport::class)->where('signable_id', $report->id)->count());
    }

    public function test_backfills_missing_signatures_for_officers_activities_and_reports(): void
    {
        ['officer' => $officer, 'activity' => $activity, 'report' => $report, 'registrar' => $registrar, 'approver' => $approver] = $this->fixtures();

        $this->artisan('alp:backfill-signatures')->assertExitCode(0);

        $officerSig = DigitalSignature::where('signable_type', AlpOfficer::class)->where('signable_id', $officer->id)->first();
        $this->assertNotNull($officerSig);
        $this->assertSame($registrar->id, $officerSig->signer_id);
        $this->assertTrue($officerSig->metadata['backfilled']);
        $this->assertSame('registrar_certification', $officerSig->metadata['stage']);
        $this->assertTrue($officerSig->signed_at->equalTo($officer->certified_at));

        $activitySig = DigitalSignature::where('signable_type', AlpActivity::class)->where('signable_id', $activity->id)->first();
        $this->assertNotNull($activitySig);
        $this->assertSame($approver->id, $activitySig->signer_id);
        $this->assertSame('activity_approval', $activitySig->metadata['stage']);

        $reportSig = DigitalSignature::where('signable_type', AlpReport::class)->where('signable_id', $report->id)->first();
        $this->assertNotNull($reportSig);
        $this->assertSame($approver->id, $reportSig->signer_id);
        $this->assertSame('report_review', $reportSig->metadata['stage']);
    }

    public function test_running_twice_does_not_create_duplicate_signatures(): void
    {
        ['officer' => $officer, 'activity' => $activity, 'report' => $report] = $this->fixtures();

        $this->artisan('alp:backfill-signatures')->assertExitCode(0);
        $this->artisan('alp:backfill-signatures')->assertExitCode(0);

        $this->assertSame(1, DigitalSignature::where('signable_type', AlpOfficer::class)->where('signable_id', $officer->id)->count());
        $this->assertSame(1, DigitalSignature::where('signable_type', AlpActivity::class)->where('signable_id', $activity->id)->count());
        $this->assertSame(1, DigitalSignature::where('signable_type', AlpReport::class)->where('signable_id', $report->id)->count());
    }

    public function test_a_real_time_signature_already_present_is_not_duplicated(): void
    {
        ['officer' => $officer, 'registrar' => $registrar] = $this->fixtures();
        app(\App\Services\DigitalSignatureService::class)->sign(
            $registrar, AlpOfficer::class, $officer->id, "ALP Officer Certification - {$officer->position}",
            'already-signed-live', ['stage' => 'registrar_certification'],
        );

        $this->artisan('alp:backfill-signatures')->assertExitCode(0);

        $this->assertSame(1, DigitalSignature::where('signable_type', AlpOfficer::class)->where('signable_id', $officer->id)->count());
    }
}
