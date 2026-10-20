<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\AttendanceDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class AttendanceDocumentsTest extends TestCase
{
    use BuildsScmData;

    private AttendanceDocuments $docs;

    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = new AttendanceDocuments(new ScmComputeService());
        $this->rules = new ScmRules();
    }

    private function row(array $profile, string $key): array
    {
        foreach ($profile['rows'] as $r) {
            if (($r['key'] ?? null) === $key) {
                return $r;
            }
        }
        $this->fail("row {$key} missing");
    }

    public function test_class_profile_counts_by_sex_with_percentages(): void
    {
        $p = $this->docs->classProfile($this->scmData(), $this->rules);

        $this->assertSame(4, $p['total']);
        $dl = $this->row($p, 'dl');
        $this->assertSame([1, 0, 1], [$dl['male'], $dl['female'], $dl['total']]);   // only s1 (GWA 1.25) is on the Director's List
        $this->assertEqualsWithDelta(0.25, $dl['pct'], 0.0001);
        $this->assertSame(1, $this->row($p, 'dl_city')['total']);
        $this->assertSame(0, $this->row($p, 'dl_regional')['total']);

        $std = $this->row($p, 'standard');
        $this->assertSame([2, 0], [$std['male'], $std['female']]);                   // s1 and s2 (2.25 ≤ 2.25); s3 has 8 pts; s4 has no GWA

        $below = $this->row($p, 'below');
        $this->assertSame([0, 1], [$below['male'], $below['female']]);               // s3 GWA 2.5; s4 (null) is neither meeting nor below
        $this->assertSame(1, $this->row($p, 'below_city')['total']);

        $this->assertSame(1, $this->row($p, 'low_grades')['total']);                 // s3 MATH 3.0 >= 2.75
        $this->assertSame([1, 1], [$this->row($p, 'perfect')['male'], $this->row($p, 'perfect')['female']]);
        $this->assertSame(1, $this->row($p, 'tardy_unexcused')['male']);
        $this->assertSame(0, $this->row($p, 'tardy_excused')['total']);
        $this->assertSame(1, $this->row($p, 'cutting_excused')['female']);
        $this->assertSame(1, $this->row($p, 'absent_unexcused')['female']);
        $this->assertSame(0, $this->row($p, 'exceeded')['total']);                   // Probationary is not Termination
    }

    public function test_attendance_graph_counts_students_per_month(): void
    {
        $g = $this->docs->attendanceGraph($this->scmData());

        $this->assertSame(['JULY', 'AUGUST', 'SEPTEMBER'], $g['months']);
        $this->assertSame([3, 3, 4], $g['series']['Perfect Attendance']);
        $this->assertSame([1, 0, 0], $g['series']['Tardies']);
        $this->assertSame([0, 1, 0], $g['series']['Cutting Class']);
        $this->assertSame([0, 1, 0], $g['series']['Absences']);
    }

    public function test_infraction_counts_unexcused_students_and_reason_percentages(): void
    {
        $i = $this->docs->attendanceInfraction($this->scmData());

        $this->assertSame(['Unexcused Tardies', 1, 0.25], [$i['summary'][0]['label'], $i['summary'][0]['students'], $i['summary'][0]['pct']]);
        $this->assertSame(1, $i['summary'][1]['students']);                          // Unexcused Absences (s3)
        $this->assertSame(0, $i['summary'][2]['students']);                          // Unexcused Cutting Class (s3's cutting was excused)
        $this->assertSame(3, $i['reasons']['tardies']['total']);
        $this->assertSame('overslept', $i['reasons']['tardies']['rows'][0]['reason']);
        $this->assertEqualsWithDelta(2 / 3, $i['reasons']['tardies']['rows'][0]['pct'], 0.0001);
        $this->assertSame([], $i['reasons']['absences']['rows']);
    }

    public function test_attendance_summary_rows_and_sex_summary(): void
    {
        $s = $this->docs->attendanceSummary($this->scmData());

        $this->assertCount(2, $s['males']);
        $this->assertCount(2, $s['females']);
        $this->assertSame(['T' => 1, 'CC' => 0, 'A' => 0, 'perfect' => false], $s['males'][0]['months']['2026-07']);
        $this->assertSame(1, $s['males'][0]['no']);
        $this->assertSame(1, $s['females'][0]['no']);                                // numbering restarts for females
        $this->assertSame(1, $s['summary']['M']['UT']['2026-07']);
        $this->assertSame(1, $s['summary']['M']['UT']['Q']);
        $this->assertSame(1, $s['summary']['F']['ECC']['2026-08']);
        $this->assertSame(1, $s['summary']['M']['perfect']['Q']);                    // s2
    }

    public function test_unexcused_summary_spans_the_school_year_to_date(): void
    {
        $data = $this->scmData();
        $data['meta']['months'] = [['key' => '2026-10', 'label' => 'OCTOBER']];            // a Q2 packet: the quarter has one month…
        $data['meta']['ytd_months'] = [['key' => '2026-08', 'label' => 'AUGUST'], ['key' => '2026-10', 'label' => 'OCTOBER']];   // …the year has two
        $data['students'][2]['ytd_months'] = ['2026-08' => 8.0, '2026-10' => 1.0];
        $data['students'][2]['unexcused_points'] = 9.0;

        $u = $this->docs->unexcusedSummary($data, $this->rules);

        $this->assertSame(['AUGUST', 'OCTOBER'], array_column($u['months'], 'label'));
        $this->assertSame(['2026-08' => 8.0, '2026-10' => 1.0], $u['females'][0]['months']);
        $this->assertSame(9.0, $u['females'][0]['total']);
    }

    public function test_unexcused_summary_shows_monthly_points_total_and_standing(): void
    {
        $u = $this->docs->unexcusedSummary($this->scmData(), $this->rules);

        $this->assertSame(0.2, $u['males'][0]['months']['2026-07']);
        $this->assertNull($u['males'][0]['months']['2026-08']);
        $this->assertSame('Good Standing', $u['males'][0]['remark']);
        $this->assertSame(8.0, $u['females'][0]['total']);
        $this->assertSame('Probationary', $u['females'][0]['remark']);
        $this->assertSame(['0 – 7.99', 'Good Standing'], [$u['legend'][0]['range'], $u['legend'][0]['remark']]);
        $this->assertSame('13 and above', $u['legend'][2]['range']);
    }
}
