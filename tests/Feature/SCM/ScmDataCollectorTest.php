<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmDataCollectorTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
    }

    private function collect(): array
    {
        return app(ScmDataCollector::class)->collect($this->makeScmPacket());
    }

    public function test_collects_ordered_roster_grades_attendance_and_meta(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true, 1);
        $this->addSubjectItem('ENGLISH 1', 'english 1', 1.0, false, 2);
        $girl = $this->makeScmStudent('ZETA', 'Zed', 'F', ['schocat' => 'Regional', 'dormer' => 'Intern']);
        $boy = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M');
        foreach ([$girl, $boy] as $id) {
            $this->enrollScm($id);
        }
        $this->enrollScm($gone, null, 'withdrawn');
        $this->makeScmClassRecord('Math 1', [$boy => 90, $girl => null]);      // the girl has no math scores
        $this->makeScmClassRecord('English 1', [$boy => 80, $girl => 85]);

        $teacher = User::factory()->create();
        $date = AttendanceDate::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => '2026-07-06', 'taken_by' => $teacher->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $date->id, 'student_id' => $boy, 'status' => 'tardy', 'excused_status' => 'unexcused']);

        $data = $this->collect();

        $this->assertSame([$boy, $girl], array_column($data['students'], 'id'));      // boys first; withdrawn student excluded
        [$b, $g] = $data['students'];
        $this->assertSame(['M', 'City', false], [$b['sex'], $b['scholar'], $b['dormer']]);
        $this->assertSame(['F', 'Regional', true], [$g['sex'], $g['scholar'], $g['dormer']]);
        $this->assertNotNull($b['gwa']);
        $this->assertNotNull($b['smct']);
        $this->assertSame(floor($b['gwa'] * 100) / 100, $b['gwa_display']);
        $this->assertNull($g['gwa']);                                                  // missing MATH 1 → null, never 0
        $this->assertSame(0.2, $b['unexcused_points']);
        $this->assertFalse($b['perfect']);
        $this->assertTrue($g['perfect']);
        $this->assertSame('Good Standing', $b['standing']);
        $this->assertSame(['2026-07', '2026-08', '2026-09'], array_column($data['meta']['months'], 'key'));
        $this->assertSame('First Quarter', $data['meta']['quarter_label']);
        $this->assertSame('2026-2027', $data['meta']['school_year']);
        $this->assertSame(['MATH 1', 'ENGLISH 1'], array_column($data['subjects'], 'label'));
    }

    public function test_standing_points_are_school_year_to_date_while_quarter_months_stay_quarter_only(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1');
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);
        $sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($sid);
        $teacher = User::factory()->create();
        for ($d = 3; $d <= 11; $d++) {                                                     // nine unexcused absences, all in a Q1 month
            $day = AttendanceDate::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => sprintf('2026-08-%02d', $d), 'taken_by' => $teacher->id]);
            AttendanceRecord::create(['homeroom_attendance_date_id' => $day->id, 'student_id' => $sid, 'status' => 'absent', 'excused_status' => 'unexcused']);
        }

        $data = app(ScmDataCollector::class)->collect($this->makeScmPacket(2));
        $s = $data['students'][0];

        $this->assertSame([], $s['months']);                                               // quarter documents see only Q2 months
        $this->assertSame(9.0, $s['ytd_months']['2026-08']);
        $this->assertSame(9.0, $s['unexcused_points']);                                    // SoUACT total / standing are school-year-to-date
        $this->assertSame('Probationary', $s['standing']);
        $this->assertSame('2026-07', $data['meta']['ytd_months'][0]['key']);
        $this->assertSame('2026-12', end($data['meta']['ytd_months'])['key']);
    }

    public function test_compliance_slot_is_excluded_from_gwa_for_everyone(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true, 1);
        $this->addSubjectItem('VAL ED 1', 'val ed', 1.0, false, 2);
        $a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $b = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($a);
        $this->enrollScm($b);
        $this->makeScmClassRecord('Math 1', [$a => 90, $b => 85]);
        $this->makeScmClassRecord('Val Ed 1', [$a => 80], true);                       // $b has no Val Ed row at all

        $data = $this->collect();

        $this->assertTrue($data['students'][0]['grades']['VAL ED 1']['compliance']);
        $this->assertNotNull($data['students'][0]['gwa']);
        $this->assertNotNull($data['students'][1]['gwa']);                             // not penalised for the compliance slot
        $this->assertTrue(collect($data['subjects'])->firstWhere('label', 'VAL ED 1')['compliance']);
    }

    public function test_low_grade_details_are_attached_for_low_grades_only(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1');
        $a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($a);
        $this->makeScmClassRecord('Math 1', [$a => 45]);                              // 45% → a failing GE (> 2.75, so a low grade)

        $s = $this->collect()['students'][0];

        $this->assertArrayHasKey('MATH 1', $s['low_details']);
        $this->assertNull($s['low_details']['MATH 1']['previous']);                    // quarter 1
        $this->assertSame('45/100', $s['low_details']['MATH 1']['breakdown'][0]['score']);
    }

    public function test_missing_subject_group_items_throws_a_domain_exception(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SCM Settings');
        $this->collect();
    }

    public function test_quarter_without_dates_throws(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1');
        \App\Models\ClassRecord\SchoolYearQuarter::where('quarter', 1)->update(['start_date' => null]);

        $this->expectException(DomainException::class);
        $this->collect();
    }

    public function test_packet_adviser_is_the_section_adviser_not_the_grade_coordinator(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1');
        $adviser = User::factory()->create(['name' => 'Lozano, Liezl Mae']);
        $coordinator = User::factory()->create(['name' => 'Orbegoso, Jenny']);
        $this->assignAdviser($adviser, $this->section);
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG7&8');

        $meta = $this->collect()['meta'];

        $this->assertStringContainsString('LOZANO', (string) $meta['adviser']);
        $this->assertStringNotContainsString('ORBEGOSO', (string) $meta['adviser']);
    }
}
