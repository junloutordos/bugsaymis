<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\BehaviorDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class BehaviorDocumentsTest extends TestCase
{
    use BuildsScmData;

    private BehaviorDocuments $docs;

    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = new BehaviorDocuments(new ScmComputeService());
        $this->rules = new ScmRules();
    }

    public function test_anecdotal_report_lists_below_standard_students_with_their_narrative(): void
    {
        $d = $this->docs->anecdotalReport($this->scmData(), $this->rules, ['3|anecdotal|' => ['narrative' => 'Often sleepy in class.', 'status' => 'For monitoring']]);

        $this->assertCount(1, $d['rows']);
        $this->assertSame('CHARLIE, Cy X.', $d['rows'][0]['name']);
        $this->assertSame('Often sleepy in class.', $d['rows'][0]['narrative']);
        $this->assertFalse($d['rows'][0]['needs_narrative']);
        $this->assertFalse($d['none']);
    }

    public function test_anecdotal_report_none_and_needs_narrative(): void
    {
        $data = $this->scmData();
        $this->assertTrue($this->docs->anecdotalReport($data, $this->rules, [])['rows'][0]['needs_narrative']);

        $data['students'][2]['smct'] = 1.5;
        $data['students'][2]['gwa'] = 1.5;
        $this->assertTrue($this->docs->anecdotalReport($data, $this->rules, [])['none']);
    }

    public function test_academic_behavior_summary_groups_cases_per_student(): void
    {
        $data = $this->scmData();
        $data['students'][0]['cases'] = [
            ['case_no' => 'D-1', 'offense' => 'Tardiness', 'date' => '2026-07-08', 'status' => 'resolved', 'sanction' => 'Warning', 'resolution' => null, 'interventions' => null],
            ['case_no' => 'D-2', 'offense' => 'Tardiness', 'date' => '2026-08-02', 'status' => 'filed', 'sanction' => null, 'resolution' => null, 'interventions' => 'Counseling'],
            ['case_no' => 'D-3', 'offense' => 'Cheating', 'date' => '2026-08-20', 'status' => 'under_review', 'sanction' => 'Warning', 'resolution' => null, 'interventions' => null],
        ];

        $d = $this->docs->academicBehaviorSummary($data);

        $this->assertCount(1, $d['rows']);
        $r = $d['rows'][0];
        $this->assertSame(['ALPHA, Al X.', 'M', 'Tardiness; Cheating', 3, 'Warning; Counseling', 'Filed'], [$r['name'], $r['sex'], $r['nature'], $r['frequency'], $r['actions'], $r['status']]);
        $this->assertSame('(MALE - 1 , FEMALE - 0 )', $d['footer']);
        $this->assertSame('**Please refer to the SDO for this part', $d['note']);
    }

    public function test_character_rating_matches_the_concha_row(): void
    {
        $ratings = [1 => array_fill_keys(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_fill(0, 7, 'VG'))];
        $ratings[1]['A'] = ['VG', 'VG', 'VG', 'E', 'E', 'VG', 'VG'];

        $d = $this->docs->characterRating($this->scmData(), $ratings);

        $a = $d['males'][0]['traits']['A'];
        $this->assertSame(['E' => 2, 'VG' => 5, 'NI' => 0, 'mode' => 'VG'], array_intersect_key($a, array_flip(['E', 'VG', 'NI', 'mode'])));
        $this->assertSame('VG', $d['males'][0]['summary']['mode']);
        $this->assertTrue($d['males'][0]['complete']);
        $this->assertSame(7, count($d['traits']));
        $this->assertSame('Integrity', $d['traits'][0]['name']);
    }

    public function test_student_without_ratings_has_null_modes_and_is_incomplete(): void
    {
        $d = $this->docs->characterRating($this->scmData(), []);

        $row = $d['males'][1];                                                       // BRAVO
        $this->assertNull($row['summary']['mode']);
        $this->assertNull($row['traits']['A']['mode']);
        $this->assertFalse($row['complete']);
        $this->assertSame(array_fill(0, 7, null), $row['traits']['A']['ratings']);
    }

    public function test_overall_mode_tie_prefers_e(): void
    {
        $ratings = [1 => [
            'A' => array_fill(0, 7, 'E'), 'B' => array_fill(0, 7, 'E'), 'C' => array_fill(0, 7, 'E'),
            'D' => array_fill(0, 7, 'VG'), 'E' => array_fill(0, 7, 'VG'), 'F' => array_fill(0, 7, 'VG'),
            'G' => array_fill(0, 7, 'NI'),
        ]];

        $this->assertSame('E', $this->docs->characterRating($this->scmData(), $ratings)['males'][0]['summary']['mode']);
    }
}
