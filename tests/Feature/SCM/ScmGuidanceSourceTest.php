<?php
// tests/Feature/SCM/ScmGuidanceSourceTest.php
namespace Tests\Feature\SCM;

use App\Models\GuidanceConsultation;
use App\Models\GuidanceSessionReport;
use App\Services\SCM\ScmGuidanceSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScmGuidanceSourceTest extends TestCase
{
    use RefreshDatabase;

    private function consult(int $requestorId, string $type, string $when, string $status = 'Done Intervention'): GuidanceConsultation
    {
        return GuidanceConsultation::create([
            'requestor_id' => $requestorId,
            'concern' => 'SECRET CONCERN',
            'description' => 'SECRET DESCRIPTION',
            'intervention' => 'SECRET INTERVENTION',
            'status' => $status,
            'consultation_type' => $type,
            'referral_category' => 'Academic, Behavior',
            'date_time_assigned' => $when,
        ]);
    }

    public function test_returns_only_in_range_student_and_referred_metadata(): void
    {
        $student = (object) ['id' => DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ])];
        $inRange = $this->consult($student->id, 'referred', '2026-08-12 10:00:00');
        $this->consult($student->id, 'student', '2026-11-30 10:00:00');          // outside the quarter
        $this->consult($student->id, 'employee', '2026-08-13 10:00:00');         // wrong type: requestor_id is a users.id
        GuidanceSessionReport::create([
            'consultation_id' => $inRange->id, 'cs_no' => 'CS-1', 'date_filed' => '2026-08-12', 'school_year' => '2026-2027',
            'client_name' => 'X', 'referral_strategies' => ['Referral'], 'concern' => 'c', 'accomplished_by' => 1,
        ]);

        $out = app(ScmGuidanceSource::class)->forStudents([$student->id], '2026-07-01', '2026-10-02');

        $this->assertCount(1, $out[$student->id]);
        $row = $out[$student->id][0];
        $this->assertSame(['id', 'date', 'type', 'categories', 'status', 'session_report'], array_keys($row));
        $this->assertSame('2026-08-12', $row['date']);
        $this->assertSame('referred', $row['type']);
        $this->assertTrue($row['session_report']);
        $this->assertStringNotContainsString('SECRET', json_encode($out));
    }

    public function test_empty_input_returns_empty(): void
    {
        $this->assertSame([], app(ScmGuidanceSource::class)->forStudents([], '2026-07-01', '2026-10-02'));
    }
}
