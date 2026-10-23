<?php

namespace Tests\Feature\SCM;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\SCM\ScmFormIntervention;
use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\PersonNameFormatter;
use App\Services\SCM\ScmDocuments;
use App\Services\SCM\ScmGradeSource;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmAcademicPerformanceFormTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $sid;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $good = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($this->sid);
        $this->enrollScm($good);
        $this->record = $this->makeScmClassRecord('Math 1', [$this->sid => 45, $good => 95]);   // only ALPHA is low
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private $record;

    private function forms(?ScmPacket $packet = null): array
    {
        return app(ScmPacketService::class)->viewModel(($packet ?? $this->packet)->fresh())['documents'][ScmDocuments::FORM];
    }

    private function save(array $rows, ?int $sid = null)
    {
        return $this->actingAs($this->adviser)->putJson(route('scm.packets.form-interventions.upsert', $this->packet), [
            'student_id' => $sid ?? $this->sid, 'subject_key' => 'MATH 1', 'rows' => $rows,
        ]);
    }

    public function test_only_low_grade_students_get_a_form_with_components_total_and_grades(): void
    {
        $doc = $this->forms();

        $this->assertCount(1, $doc['forms']);
        $f = $doc['forms'][0];
        $this->assertSame([$this->sid, 'MATH 1', 'Math 1'], [$f['student_id'], $f['subject_key'], $f['subject']]);
        $this->assertSame('Written Work (100%)', $f['components'][0]['label']);
        $this->assertSame('45/100', $f['components'][0]['raw']);
        $this->assertEqualsWithDelta(45.0, $f['components'][0]['percent'], 0.001);
        $this->assertEqualsWithDelta(45.0, $f['total'], 0.001);
        $this->assertNull($f['previous']);                                   // quarter 1
        $this->assertSame($f['tentative'], $f['final']);                    // no blending in quarter 1
        $this->assertGreaterThanOrEqual(2.75, $f['final']);
        $this->assertNotEmpty($f['teacher']);
    }

    public function test_second_quarter_carries_previous_and_a_tentative_average_before_the_final_grade(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 40], false, 100, 2, $this->record);
        \App\Models\ClassRecord\SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);
        $packet = $this->makeScmPacket(2);
        $q1 = app(ScmGradeSource::class)->runningGrades($this->record->fresh(), 1)[$this->sid][1];

        $f = $this->forms($packet)['forms'][0];

        $this->assertSame($q1, $f['previous']);
        $this->assertNotNull($f['tentative']);
        $this->assertGreaterThanOrEqual($f['final'], $f['tentative']);       // final is truncated/transmuted down from the average
        $this->assertSame($f['final'], app(ScmPacketService::class)->viewModel($packet->fresh())['documents']['low_grade_report']['entries'][0]['present_grade']);
    }

    public function test_anecdotal_text_is_assembled_from_the_low_grade_narrative(): void
    {
        ScmNarrative::create([
            'packet_id' => $this->packet->id, 'student_id' => $this->sid, 'kind' => 'low_grade', 'subject_key' => 'MATH 1',
            'fields' => ['observable_academic' => 'Late submissions', 'reasons' => 'Overslept'],
        ]);

        $this->assertSame("Academic: Late submissions\nReasons given by the student: Overslept", $this->forms()['forms'][0]['anecdotal']);
    }

    public function test_adviser_saves_dated_interventions_and_they_replace_the_previous_set(): void
    {
        $this->save([
            ['date' => '2026-09-01', 'intervention' => 'Remedial quiz', 'remarks' => 'Improved'],
            ['date' => null, 'intervention' => '   ', 'remarks' => 'ignored: blank intervention'],
            ['date' => '2026-09-08', 'intervention' => 'Parent conference', 'remarks' => null],
        ])->assertOk()->assertJson(['ok' => true, 'saved' => 2]);

        $rows = $this->forms()['forms'][0]['interventions'];
        $this->assertSame(['Remedial quiz', 'Parent conference'], array_column($rows, 'intervention'));
        $this->assertSame('2026-09-01', $rows[0]['date']);

        $this->save([['date' => '2026-09-15', 'intervention' => 'Peer tutoring']])->assertOk();
        $this->assertSame(1, ScmFormIntervention::count());
        $this->assertSame($this->adviser->id, ScmFormIntervention::first()->updated_by);
    }

    public function test_interventions_are_frozen_with_the_submit_snapshot(): void
    {
        $this->save([['date' => '2026-09-01', 'intervention' => 'Remedial quiz']])->assertOk();
        app(ScmPacketService::class)->submit($this->packet->fresh(), $this->adviser->id);
        ScmFormIntervention::query()->update(['intervention' => 'Changed after submit']);

        $this->assertSame('Remedial quiz', $this->forms()['forms'][0]['interventions'][0]['intervention']);
    }

    public function test_frozen_packet_rejects_edits(): void
    {
        ScmPacket::whereKey($this->packet->id)->update(['status' => 'submitted']);

        $this->save([['intervention' => 'Too late']])->assertStatus(422);
        $this->assertSame(0, ScmFormIntervention::count());
    }

    public function test_a_user_who_cannot_edit_the_section_is_forbidden(): void
    {
        $stranger = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);

        $this->actingAs($stranger)->putJson(route('scm.packets.form-interventions.upsert', $this->packet), [
            'student_id' => $this->sid, 'subject_key' => 'MATH 1', 'rows' => [],
        ])->assertForbidden();
    }

    public function test_more_rows_than_the_form_has_room_for_is_rejected(): void
    {
        $this->save(array_fill(0, 7, ['intervention' => 'x']))->assertStatus(422);
    }

    public function test_student_outside_the_roster_is_rejected(): void
    {
        $this->save([['intervention' => 'x']], $this->makeScmStudent('OUTSIDER', 'Ou'))->assertStatus(422);
    }

    public function test_forms_pdf_renders_all_one_and_404s_when_nothing_matches(): void
    {
        $this->save([['date' => '2026-09-01', 'intervention' => 'Remedial quiz']])->assertOk();

        $all = $this->actingAs($this->adviser)->get(route('scm.packets.forms.pdf', $this->packet));
        $all->assertOk();
        $this->assertSame('application/pdf', $all->headers->get('Content-Type'));
        $this->assertSame('%PDF', substr($all->getContent(), 0, 4));
        $this->assertMatchesRegularExpression('/\/MediaBox\s*\[\s*0\s+0\s+612(\.\d+)?\s+792(\.\d+)?\s*\]/', $all->getContent());   // Letter

        $one = $this->actingAs($this->adviser)->get(route('scm.packets.forms.pdf', ['packet' => $this->packet, 'student_id' => $this->sid, 'subject_key' => 'MATH 1']));
        $one->assertOk();

        $this->actingAs($this->adviser)->get(route('scm.packets.forms.pdf', ['packet' => $this->packet, 'student_id' => 999999]))->assertNotFound();
    }

    private function unitOf(User $head): AcademicUnit
    {
        return AcademicUnit::create([
            'school_year_id' => $this->sy->id, 'code' => 'MATH-'.uniqid(), 'name' => 'Mathematics Unit',
            'unit_type' => 'department', 'head_user_id' => $head->id, 'is_active' => true,
        ]);
    }

    public function test_unit_head_comes_from_the_teachers_academic_unit(): void
    {
        $head = User::factory()->create();
        User::whereKey($this->record->teacher_id)->update(['academic_unit_id' => $this->unitOf($head)->id]);

        $f = $this->forms()['forms'][0];

        $this->assertSame(app(PersonNameFormatter::class)->formal($head), $f['unit_head']);
        $this->assertSame('Academic Unit Head', $f['unit_head_role']);
    }

    public function test_no_unit_head_prints_blank_when_the_teachers_unit_has_none(): void
    {
        $f = $this->forms()['forms'][0];

        $this->assertNull($f['unit_head']);
        $this->actingAs($this->adviser)->get(route('scm.packets.forms.pdf', $this->packet))->assertOk();
    }

    public function test_a_teacher_who_heads_their_unit_is_noted_by_the_assistant_cid_chief_for_academic_affairs(): void
    {
        ScmSignatory::create(['role_key' => 'acid_aa', 'display_name' => 'GRETCHEN E.', 'title' => 'Assistant CID Chief for Academic Affairs', 'sort' => 1]);
        $teacher = User::find($this->record->teacher_id);
        User::whereKey($teacher->id)->update(['academic_unit_id' => $this->unitOf($teacher)->id]);

        $f = $this->forms()['forms'][0];

        $this->assertSame('GRETCHEN E.', $f['unit_head']);
        $this->assertSame('Assistant CID Chief for Academic Affairs', $f['unit_head_role']);
    }

    public function test_a_unit_head_teacher_without_an_explicit_unit_assignment_is_still_treated_as_the_head(): void
    {
        ScmSignatory::create(['role_key' => 'acid_aa', 'display_name' => 'GRETCHEN E.', 'title' => 'Assistant CID Chief for Academic Affairs', 'sort' => 1]);
        $this->unitOf(User::find($this->record->teacher_id));              // heads a unit; users.academic_unit_id never set

        $this->assertSame('GRETCHEN E.', $this->forms()['forms'][0]['unit_head']);
    }

    public function test_unit_head_is_frozen_with_the_submit_snapshot(): void
    {
        $head = User::factory()->create();
        $unit = $this->unitOf($head);
        User::whereKey($this->record->teacher_id)->update(['academic_unit_id' => $unit->id]);
        app(ScmPacketService::class)->submit($this->packet->fresh(), $this->adviser->id);
        AcademicUnit::whereKey($unit->id)->update(['head_user_id' => User::factory()->create()->id]);

        $this->assertSame(app(PersonNameFormatter::class)->formal($head), $this->forms()['forms'][0]['unit_head']);
    }

    public function test_the_typed_name_signatory_is_gone(): void
    {
        $this->assertNull(ScmSignatory::where('role_key', 'academic_unit_head')->first());
    }
}
