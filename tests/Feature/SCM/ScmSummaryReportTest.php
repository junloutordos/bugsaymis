<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmSummaryReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SWR-2026-0021 — campus-wide Summary Report for the Scholarship Committee Meeting, folded up from the advisers' packets. */
class ScmSummaryReportTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    /** @var array<int,array> packet id => view model the mocked service returns */
    private array $vms = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->mock(ScmPacketService::class, fn ($m) => $m->shouldReceive('viewModel')->andReturnUsing(fn (ScmPacket $p) => $this->vms[$p->id]));
    }

    /** A packet view model with one student per spec: [gwa, smct, standing, lowGrade?, inDirectorsList?, hasCase?, sex = 'M']. */
    private function vm(array $students): array
    {
        $grading = ['M' => [], 'F' => []];
        $unexcused = ['M' => [], 'F' => []];
        $dl = ['M' => 0, 'F' => 0];
        $low = ['M' => 0, 'F' => 0];
        $cases = [];
        $roster = [];
        foreach ($students as $i => $st) {
            [$gwa, $smct, $standing, $isLow, $isDl, $hasCase] = $st;
            $sex = $st[6] ?? 'M';
            $grading[$sex][] = ['no' => $i + 1, 'name' => "S{$i}", 'gwa' => $gwa, 'smct' => $smct];
            $unexcused[$sex][] = ['no' => $i + 1, 'name' => "S{$i}", 'remark' => $standing];
            $roster[] = ['id' => $i, 'sex' => $sex];
            $dl[$sex] += $isDl ? 1 : 0;
            $low[$sex] += $isLow ? 1 : 0;
            if ($hasCase) {
                $cases[] = ['name' => 'x', 'sex' => $sex];
            }
        }

        return [
            'meta' => ['rules' => ['standard_gwa' => 2.25]],
            'roster' => $roster,
            'documents' => [
                'grading_sheet' => ['males' => $grading['M'], 'females' => $grading['F']],
                'unexcused_summary' => ['males' => $unexcused['M'], 'females' => $unexcused['F']],
                'directors_list' => ['count' => ['male' => $dl['M'], 'female' => $dl['F']]],
                'low_grade_summary' => ['count' => ['male' => $low['M'], 'female' => $low['F']]],
                'academic_behavior_summary' => ['rows' => $cases],
            ],
        ];
    }

    private function packetFor(int $level, string $status, array $students, ?string $name = null): ScmPacket
    {
        $section = $this->makeScmSection($level, $name ? ['sectionname' => $name] : []);
        $packet = ScmPacket::create(['section_id' => $section->id, 'school_year_id' => $this->sy->id, 'quarter' => 1, 'status' => $status]);
        $this->vms[$packet->id] = $this->vm($students);

        return $packet;
    }

    private function build(bool $finalOnly = false): array
    {
        return app(ScmSummaryReportService::class)->build($this->sy, 1, $finalOnly);
    }

    public function test_numbers_are_folded_up_per_grade_level_with_a_total_row(): void
    {
        // Grade 7: two sections.
        $this->packetFor(7, 'submitted', [
            [1.20, 1.30, 'Good Standing', false, true, false],
            [2.25, 2.25, 'Good Standing', false, false, false],      // exactly 2.25 is NOT below standard
            [2.30, 2.40, 'Probationary', true, false, true],         // substandard GWA and SMCT, low grade, with a case
        ]);
        $this->packetFor(7, 'locked', [[1.50, 1.40, 'Good Standing', false, true, false]]);
        // Grade 8: one section.
        $this->packetFor(8, 'checked', [[2.80, 2.10, 'Termination', true, false, true]]);

        $r = $this->build(true);
        $g7 = collect($r['rows'])->firstWhere('level', 7);
        $g8 = collect($r['rows'])->firstWhere('level', 8);

        $this->assertSame([4, 2, 3, 1, 1, 1, 1.20, 2.30, 1], [
            $g7['students'], $g7['directors_list'], $g7['good_standing'], $g7['substandard_gwa'], $g7['substandard_smct'],
            $g7['low_grade'], $g7['best'], $g7['worst'], $g7['problems'],
        ]);
        $this->assertSame([1, 0, 0, 1, 0, 1, 2.80, 2.80, 1], [
            $g8['students'], $g8['directors_list'], $g8['good_standing'], $g8['substandard_gwa'], $g8['substandard_smct'],
            $g8['low_grade'], $g8['best'], $g8['worst'], $g8['problems'],
        ]);
        $t = $r['total'];
        $this->assertSame([5, 2, 3, 2, 1, 2, 1.20, 2.80, 2], [
            $t['students'], $t['directors_list'], $t['good_standing'], $t['substandard_gwa'], $t['substandard_smct'],
            $t['low_grade'], $t['best'], $t['worst'], $t['problems'],
        ]);
        // the world's own empty Grade 7 section has no packet, so 3 of 4 sections are counted
        $this->assertSame(['sections' => 4, 'sections_counted' => 3], ['sections' => $t['sections'], 'sections_counted' => $t['sections_counted']]);
    }

    public function test_best_and_worst_gwa_are_truncated_not_rounded_and_null_when_nobody_has_one(): void
    {
        $this->packetFor(9, 'submitted', [[1.999, 1.0, 'Good Standing', false, false, false], [null, null, 'Good Standing', false, false, false]]);

        $g9 = collect($this->build(true)['rows'])->firstWhere('level', 9);
        $g10 = collect($this->build(true)['rows'])->firstWhere('level', 10);

        $this->assertSame(1.99, $g9['best']);
        $this->assertSame(1.99, $g9['worst']);
        $this->assertNull($g10['best']);
    }

    public function test_drafts_are_counted_by_default_and_left_out_when_final_only(): void
    {
        $this->packetFor(7, 'submitted', [[1.5, 1.5, 'Good Standing', false, true, false]], 'Alpha');
        $this->packetFor(7, 'draft', [[2.9, 2.9, 'Good Standing', true, false, false]], 'Bravo');
        $this->makeScmSection(7, ['sectionname' => 'Charlie']);          // no packet at all

        $r = $this->build(true);
        $this->assertSame(1, $r['rows'][0]['students']);
        $this->assertFalse($r['complete']);
        $this->assertTrue($r['tentative']);
        $uncounted = collect($r['coverage'])->where('level', 7)->where('counted', false)->pluck('section')->sort()->values()->all();
        $this->assertSame(collect(['Bravo', 'Charlie', $this->section->sectionname])->sort()->values()->all(), $uncounted);

        $withDrafts = $this->build();
        $this->assertSame(['sections_final' => 1, 'sections_draft' => 1], ['sections_final' => $withDrafts['rows'][0]['sections_final'], 'sections_draft' => $withDrafts['rows'][0]['sections_draft']]);
        $this->assertSame(2, $withDrafts['rows'][0]['students']);
        $this->assertSame(1, $withDrafts['rows'][0]['low_grade']);
        $this->assertSame(collect(['Charlie', $this->section->sectionname])->sort()->values()->all(), collect($withDrafts['coverage'])->where('counted', false)->pluck('section')->sort()->values()->all());
    }

    public function test_the_report_is_complete_when_every_section_has_a_counted_packet(): void
    {
        ScmPacket::query()->delete();
        $this->vms = [];
        \App\Models\FacultyLoading\Section::query()->delete();
        $this->packetFor(7, 'locked', [[1.5, 1.5, 'Good Standing', false, true, false]]);

        $r = $this->build(true);
        $this->assertTrue($r['complete']);
        $this->assertFalse($r['tentative']);
    }

    public function test_a_report_with_draft_sections_is_tentative_even_when_every_section_is_counted(): void
    {
        ScmPacket::query()->delete();
        $this->vms = [];
        \App\Models\FacultyLoading\Section::query()->delete();
        $this->packetFor(7, 'draft', [[1.5, 1.5, 'Good Standing', false, true, false]]);

        $r = $this->build();
        $this->assertTrue($r['complete']);
        $this->assertTrue($r['tentative']);
    }

    public function test_elective_and_science_pool_sections_are_left_out_of_the_report_and_the_packet_index(): void
    {
        $this->makeScmSection(7, ['sectionname' => 'ELEC-Robotics']);
        $this->makeScmSection(7, ['sectionname' => 'SCI-Chem']);
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);

        $names = collect($this->build()['coverage'])->pluck('section');
        $this->assertFalse($names->contains('ELEC-Robotics'));
        $this->assertFalse($names->contains('SCI-Chem'));

        $this->actingAs($reviewer)->get(route('scm.index'))->assertOk()->assertInertia(function ($page) {
            $sections = collect($page->toArray()['props']['sections'])->pluck('name');
            $this->assertFalse($sections->contains('ELEC-Robotics'));
            $this->assertFalse($sections->contains('SCI-Chem'));
            $this->assertTrue($sections->contains($this->section->sectionname));
        });
    }

    public function test_signatories_follow_the_layout(): void
    {
        ScmSignatory::create(['role_key' => 'acid_aa', 'display_name' => 'Gretchen Mae B. Empuesto', 'title' => 'Assistant CID Chief for Academic Affairs', 'sort' => 1, 'mode' => 'manual']);
        ScmSignatory::create(['role_key' => 'acid_sa', 'display_name' => 'John Ridan D. Dechusa', 'title' => 'Assistant CID Chief for Student Affairs', 'sort' => 2, 'mode' => 'manual']);
        ScmSignatory::create(['role_key' => 'cid_chief', 'display_name' => 'Michelle B. Fernando, PhD', 'title' => 'Chief, Curriculum and Instruction Division', 'sort' => 3, 'mode' => 'manual']);
        ScmSignatory::create(['role_key' => 'campus_director', 'display_name' => 'Melba C. Patacsil, PhD', 'title' => 'Campus Director', 'sort' => 4, 'mode' => 'manual']);

        $sg = $this->build()['signatories'];

        $this->assertSame(['Gretchen Mae B. Empuesto', 'John Ridan D. Dechusa'], array_column($sg['prepared'], 'name'));
        $this->assertSame('Michelle B. Fernando, PhD', $sg['verified'][0]['name']);
        $this->assertSame('Campus Director', $sg['noted'][0]['title']);
    }

    public function test_only_reviewers_who_see_every_section_may_open_the_report_and_export_it(): void
    {
        $this->packetFor(7, 'submitted', [[1.5, 1.5, 'Good Standing', false, true, false]]);
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);
        $adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($adviser, $this->section);

        $this->actingAs($adviser)->get(route('scm.summary-report.index'))->assertForbidden();
        $this->actingAs($adviser)->get(route('scm.summary-report.pdf'))->assertForbidden();
        $this->actingAs($adviser)->get(route('scm.summary-report.xlsx'))->assertForbidden();

        $this->actingAs($reviewer)->get(route('scm.summary-report.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('SCM/SummaryReport')->where('report.total.students', 1)->where('report.ordinal', 'First'));
    }

    public function test_every_metric_is_split_by_sex_and_male_plus_female_equals_the_total(): void
    {
        $this->packetFor(7, 'submitted', [
            [1.20, 1.30, 'Good Standing', false, true, false, 'M'],
            [2.30, 2.40, 'Probationary', true, false, true, 'M'],
            [1.80, 1.70, 'Good Standing', false, true, false, 'F'],
            [2.60, 2.10, 'Good Standing', true, false, true, 'F'],
            [2.00, 2.00, 'Good Standing', false, true, false, 'F'],
        ]);
        $this->packetFor(7, 'locked', [[2.999, 2.50, 'Termination', true, false, false, 'F']]);

        $r = $this->build(true);
        $g7 = collect($r['rows'])->firstWhere('level', 7);
        $keys = ['students', 'directors_list', 'good_standing', 'substandard_gwa', 'substandard_smct', 'low_grade', 'problems'];

        $this->assertSame([2, 1, 1, 1, 1, 1, 1], array_map(fn ($k) => $g7['male'][$k], $keys));
        $this->assertSame([4, 2, 3, 2, 1, 2, 1], array_map(fn ($k) => $g7['female'][$k], $keys));
        $this->assertSame([1.20, 2.30], [$g7['male']['best'], $g7['male']['worst']]);
        $this->assertSame([1.80, 2.99], [$g7['female']['best'], $g7['female']['worst']]);   // 2.999 truncated, never rounded

        foreach ([...$r['rows'], $r['total']] as $row) {
            foreach ($keys as $k) {
                $this->assertSame($row[$k], $row['male'][$k] + $row['female'][$k], "{$k} M+F must equal Total");
            }
        }
        $this->assertSame(2, $r['total']['male']['students']);
        $this->assertSame(4, $r['total']['female']['students']);
        $this->assertSame(1.20, $r['total']['best']);
        $this->assertNull(collect($r['rows'])->firstWhere('level', 8)['male']['best']);
    }

    public function test_the_pdf_and_excel_exports_render(): void
    {
        $this->packetFor(7, 'submitted', [[1.5, 1.5, 'Good Standing', false, true, false, 'M'], [1.7, 1.6, 'Good Standing', false, false, false, 'F']]);
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);

        $pdf = $this->actingAs($reviewer)->get(route('scm.summary-report.pdf'));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $xlsx = $this->actingAs($reviewer)->get(route('scm.summary-report.xlsx'));
        $xlsx->assertOk();
        $this->assertStringContainsString('SCM_Summary_Report_Q1_2026-2027.xlsx', $xlsx->headers->get('content-disposition'));
    }

    public function test_the_pdf_fits_on_one_page_even_when_tentative_with_all_four_signatories(): void
    {
        ScmSignatory::create(['role_key' => 'acid_aa', 'display_name' => 'Gretchen Mae B. Empuesto', 'title' => 'Assistant CID Chief for Academic Affairs', 'sort' => 1, 'mode' => 'manual']);
        ScmSignatory::create(['role_key' => 'acid_sa', 'display_name' => 'John Ridan D. Dechusa', 'title' => 'Assistant CID Chief for Student Affairs', 'sort' => 2, 'mode' => 'manual']);
        ScmSignatory::create(['role_key' => 'cid_chief', 'display_name' => 'Michelle B. Fernando, PhD', 'title' => 'Chief, Curriculum and Instruction Division', 'sort' => 3, 'mode' => 'manual']);
        ScmSignatory::create(['role_key' => 'campus_director', 'display_name' => 'Melba C. Patacsil, PhD', 'title' => 'Campus Director', 'sort' => 4, 'mode' => 'manual']);
        $this->packetFor(7, 'draft', [[1.5, 1.5, 'Good Standing', false, true, false, 'M'], [1.7, 1.6, 'Good Standing', false, false, false, 'F']]);
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);

        $bytes = $this->actingAs($reviewer)->get(route('scm.summary-report.pdf'))->assertOk()->getContent();

        // the M/F/Total rows once pushed the signatures onto a second, otherwise empty page
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page[^s]/', $bytes));
    }
}
