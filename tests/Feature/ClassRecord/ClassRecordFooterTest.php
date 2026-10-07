<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordFooterBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class ClassRecordFooterTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function footer($record, $quarter): array
    {
        return app(ClassRecordFooterBuilder::class)->build($record->fresh(), $quarter);
    }

    public function test_unsigned_record_resolves_names_from_current_holders_with_blank_dates(): void
    {
        $teacher = User::factory()->create(['name' => 'Tess Teacher']);
        $this->unitHeadFor($teacher);
        $this->cidChief();
        $record = $this->makeRecord($teacher);
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertCount(3, $f['signatories']);
        [$prepared, $auhRow, $cidRow] = $f['signatories'];
        $this->assertSame('prepared', $prepared['key']);
        $this->assertSame('Subject Teacher', $prepared['position']);
        $this->assertStringContainsStringIgnoringCase('TESS', $prepared['name']);
        $this->assertSame(mb_strtoupper($auhRow['name']), $auhRow['name']);
        $this->assertNotSame('', $auhRow['name']);
        $this->assertSame('Academic Unit Head', $auhRow['position']);
        $this->assertSame('Curriculum and Instruction Division Chief', $cidRow['position']);
        $this->assertNotSame('', $cidRow['name']);
        $this->assertFalse($prepared['signed']);
        $this->assertFalse($f['has_signature']);
        $this->assertSame(['Date submitted:'], array_column($prepared['dates'], 'label'));
        $this->assertSame('', $prepared['dates'][0]['value']);
    }

    public function test_footer_names_the_acidaa_when_the_teacher_is_the_unit_head(): void
    {
        $teacher = User::factory()->create(['name' => 'Hank Head']);
        $office = \App\Models\Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $teacher->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();
        $this->makeAcidaa(User::factory()->create(['name' => 'Alma Acidaa']));
        $record = $this->makeRecord($teacher);

        $auhRow = $this->footer($record, $this->makeQuarter($record))['signatories'][1];

        $this->assertSame('Assistant CID Chief for Academic Affairs', $auhRow['position']);
        $this->assertStringContainsStringIgnoringCase('ALMA', $auhRow['name']);
        $this->assertStringNotContainsStringIgnoringCase('HANK', $auhRow['name']);
    }

    public function test_no_unit_head_and_no_cid_chief_renders_blank_names_without_error(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame('', $f['signatories'][1]['name']);
        $this->assertSame('', $f['signatories'][2]['name']);
    }

    public function test_signed_stages_show_signer_and_stage_dates(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();

        $f = $this->footer($record, $quarter);

        $this->assertTrue($f['has_signature']);
        foreach ($f['signatories'] as $row) {
            $this->assertTrue($row['signed'], $row['key']);
            $this->assertNotNull($row['signed_at']);
        }
        $this->assertSame(['Date received:', 'Date checked:'], array_column($f['signatories'][1]['dates'], 'label'));
        $this->assertNotSame('', $f['signatories'][1]['dates'][1]['value']);
        $this->assertStringContainsString('/verify/doc/class-record/'.$record->id, $f['verify_url']);
    }

    public function test_signatures_do_not_print_after_the_record_is_reverted_to_draft(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();

        $record->forceFill([
            'status' => 'draft', 'submitted_at' => null, 'auh_checked_at' => null,
            'auh_checked_by_id' => null, 'checked_at' => null, 'checked_by_id' => null,
        ])->save();

        $f = $this->footer($record, $quarter);

        $this->assertFalse($f['has_signature']);
        foreach ($f['signatories'] as $row) {
            $this->assertFalse($row['signed'], $row['key']);
        }
    }

    public function test_shared_record_prepared_by_does_not_crash_with_co_teachers(): void
    {
        $primary = User::factory()->create();
        $co = User::factory()->create();
        $record = $this->makeRecord($primary);
        ClassRecordTeacher::create([
            'class_record_id' => $record->id, 'user_id' => $co->id, 'subject_id' => $record->subject_id,
        ]);

        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame('prepared', $f['signatories'][0]['key']);
    }

    public function test_certifications_are_verbatim(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame('I certify that the grade breakdown used in this class record is based from the BOT approved Curriculum Guide.', $f['certifications'][0]);
        $this->assertStringStartsWith('I certify that this class record has been checked to ascertain', $f['certifications'][1]);
    }

    public function test_legend_lists_category_abbreviations_and_activities(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $quarter = $this->makeQuarter($record);
        foreach ([1, 2] as $n) {
            ClassRecordAssessment::create([
                'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
                'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
                'assessment_number' => $n, 'title' => "Module {$n}", 'activity_date' => '2025-08-1'.$n,
                'max_score' => 10, 'sort_order' => $n,
            ]);
        }

        $f = $this->footer($record, $quarter->fresh());

        $abbr = collect($f['legend']['abbreviations']);
        $this->assertTrue($abbr->contains(fn ($r) => $r['abbr'] === 'FA1,2' && $r['meaning'] === 'Formative'));
        foreach (['T' => 'Total', 'TW%' => 'Total Weighted Percentage', 'GE' => 'General Equivalent', 'AE' => 'Adjectival Equivalent'] as $k => $v) {
            $this->assertTrue($abbr->contains(fn ($r) => $r['abbr'] === $k && $r['meaning'] === $v), $k);
        }
        $this->assertSame('FA1', $f['legend']['activities'][0]['label']);
        $this->assertSame('Module 1', $f['legend']['activities'][0]['title']);
        $this->assertStringContainsString('2025-08-11', $f['legend']['activities'][0]['date']);
    }

    public function test_legend_numbers_by_date_and_skips_non_graded(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $quarter = $this->makeQuarter($record);
        // Stored numbers are out of date order; #3 is non-graded.
        foreach ([[1, 'Late', '2025-09-20', true], [2, 'Early', '2025-08-05', true], [3, 'Ungraded', '2025-08-01', false]] as [$n, $title, $date, $graded]) {
            ClassRecordAssessment::create([
                'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
                'assessment_type' => 'formative', 'is_graded' => $graded, 'is_major' => false,
                'assessment_number' => $n, 'title' => $title, 'activity_date' => $date,
                'max_score' => 10, 'sort_order' => $n,
            ]);
        }

        $f = $this->footer($record, $quarter->fresh());

        $this->assertSame(['FA1', 'FA2'], array_column($f['legend']['activities'], 'label'));
        $this->assertSame(['Early', 'Late'], array_column($f['legend']['activities'], 'title'));
        $this->assertTrue(collect($f['legend']['abbreviations'])->contains(fn ($r) => $r['abbr'] === 'FA1,2'));
    }

    public function test_display_number_follows_date_position_but_exams_keep_stored_number(): void
    {
        $a = new ClassRecordAssessment(['assessment_number' => 2]);

        $this->assertSame(1, $a->displayNumber('WW', 0));
        $this->assertSame(2, $a->displayNumber('QE', 0));
    }

    public function test_quarter_without_assessments_has_an_empty_activity_list(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame([], $f['legend']['activities']);
        $this->assertSame('FA', collect($f['legend']['abbreviations'])->firstWhere('meaning', 'Formative')['abbr']);
    }

    public function test_pdf_footer_html_contains_signatories_certifications_and_legend(): void
    {
        $teacher = User::factory()->create(['name' => 'Tess Teacher']);
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);

        $html = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->footerHtml($record->fresh(), $quarter);

        foreach (['Prepared by:', 'Checked by:', 'Subject Teacher', 'Academic Unit Head',
            'Curriculum and Instruction Division Chief', 'Date submitted:', 'Date received:', 'Date checked:',
            'BOT approved Curriculum Guide', 'Legend:', 'Total Weighted Percentage'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('page-break-inside: avoid', $html);
        $this->assertStringNotContainsString('Scan to verify', $html);   // no signature yet → no QR
    }

    public function test_pdf_and_excel_footers_carry_the_acidaa_signatory(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $this->makeAcidaa(User::factory()->create(['name' => 'Alma Acidaa']));
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);

        $html = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->footerHtml($record->fresh(), $quarter);
        $text = $this->sheetText(app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportQuarter($record->fresh(), 1));

        foreach ([$html, $text] as $out) {
            $this->assertStringContainsString('Assistant CID Chief for Academic Affairs', $out);
            $this->assertStringContainsStringIgnoringCase('ALMA', $out);
        }
    }

    public function test_pdf_footer_shows_qr_once_something_is_signed(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);
        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();

        $html = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->footerHtml($record->fresh(), $quarter);

        $this->assertStringContainsString('Digitally signed', $html);
        $this->assertStringContainsString('Scan to verify', $html);
    }

    public function test_quarter_pdf_renders_with_the_footer_for_an_empty_quarter(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $this->makeQuarter($record);

        $bytes = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->exportQuarter($record->fresh(), 1);

        $this->assertStringStartsWith('%PDF', $bytes);
    }

    public function test_compliance_mode_quarter_pdf_renders_with_the_footer(): void
    {
        $option = \App\Models\ClassRecord\GradingOption::create([
            'name' => 'Compliance', 'is_active' => true, 'grading_mode' => 'compliance',
            'compliance_pass_threshold' => 0.75, 'compliance_pass_label' => 'Completed', 'compliance_fail_label' => 'Not Completed',
        ]);
        \App\Models\ClassRecord\GradingCategory::create([
            'grading_option_id' => $option->id, 'name' => 'Activities', 'code' => 'ACT',
            'weight' => 1.0, 'max_assessments' => 10, 'sort_order' => 1,
        ]);
        $record = $this->makeRecord(User::factory()->create());
        $record->update(['grading_option_id' => $option->id]);
        \App\Models\ClassRecord\ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $option->id, 'quarter' => 1, 'is_locked' => false,
        ]);

        $pdf = app(\App\Services\ClassRecord\ClassRecordPdfService::class);
        $this->assertStringStartsWith('%PDF', $pdf->exportQuarter($record->fresh(), 1));

        $html = $pdf->footerHtml($record->fresh(), \App\Models\ClassRecord\ClassRecordQuarter::where('class_record_id', $record->id)->first());
        $this->assertStringNotContainsString('General Equivalent', $html);   // GE/AE/TW% don't apply to compliance mode
    }

    private function sheetText(string $path): string
    {
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $text = [];
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->toArray(null, false, false, false) as $row) {
                foreach ($row as $v) {
                    if ($v !== null && $v !== '') {
                        $text[] = (string) $v;
                    }
                }
            }
        }

        return implode("\n", $text);
    }

    public function test_excel_quarter_has_the_template_footer(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);
        ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'assessment_number' => 1, 'title' => 'Module 1', 'activity_date' => '2025-08-11',
            'max_score' => 10, 'sort_order' => 1,
        ]);

        $path = app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportQuarter($record->fresh(), 1);
        $text = $this->sheetText($path);

        foreach (['Prepared by:', 'Checked by:', 'Subject Teacher', 'Academic Unit Head',
            'Curriculum and Instruction Division Chief', 'Date submitted:', 'Date received:', 'Date checked:',
            'BOT approved Curriculum Guide', 'Legend:', 'Activity', 'Module 1'] as $needle) {
            $this->assertStringContainsString($needle, $text, $needle);
        }
        $this->assertStringNotContainsString('Approved by:', $text);
        $this->assertStringNotContainsString('Assessment Log:', $text);
    }

    public function test_excel_footer_marks_signed_stages_and_gives_the_verify_url(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record);
        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();

        $text = $this->sheetText(app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportQuarter($record->fresh(), 1));

        $this->assertStringContainsString('Digitally signed', $text);
        $this->assertStringContainsString('/verify/doc/class-record/'.$record->id, $text);
    }

    public function test_export_all_puts_the_footer_on_every_quarter_sheet(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        foreach ([1, 2, 3, 4] as $q) {
            $this->makeQuarter($record, $q);
        }

        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load(app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportAll($record->fresh()));

        $withFooter = collect($book->getAllSheets())->filter(
            fn ($s) => str_contains(json_encode($s->toArray(null, false, false, false)), 'BOT approved Curriculum Guide')
        );
        $this->assertCount(4, $withFooter);
    }

    public function test_excel_exports_for_a_quarter_row_that_does_not_exist_yet_do_not_crash(): void
    {
        $record = $this->makeRecord(User::factory()->create());   // no quarter rows at all

        $text = $this->sheetText(app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportQuarter($record->fresh(), 1));

        $this->assertStringContainsString('Prepared by:', $text);
    }

    public function test_compliance_mode_excel_has_the_footer_and_keeps_the_compliance_rule_line(): void
    {
        $option = \App\Models\ClassRecord\GradingOption::create([
            'name' => 'Compliance', 'is_active' => true, 'grading_mode' => 'compliance',
            'compliance_pass_threshold' => 0.75, 'compliance_pass_label' => 'Completed', 'compliance_fail_label' => 'Not Completed',
        ]);
        \App\Models\ClassRecord\GradingCategory::create([
            'grading_option_id' => $option->id, 'name' => 'Activities', 'code' => 'ACT',
            'weight' => 1.0, 'max_assessments' => 10, 'sort_order' => 1,
        ]);
        $record = $this->makeRecord(User::factory()->create());
        $record->update(['grading_option_id' => $option->id]);
        \App\Models\ClassRecord\ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $option->id, 'quarter' => 1, 'is_locked' => false,
        ]);

        $text = $this->sheetText(app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportQuarter($record->fresh(), 1));

        $this->assertStringContainsString('BOT approved Curriculum Guide', $text);
        $this->assertStringContainsString('Compliance Rule: Pass threshold 75%', $text);
        $this->assertStringNotContainsString('Approved by:', $text);
    }

    public function test_footer_resolves_unit_head_and_titles_when_the_teacher_relation_is_partially_loaded(): void
    {
        $teacher = User::factory()->create(['name' => 'Tess Teacher']);
        $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);

        // Exactly how ClassRecordQuarterController::exportPdf loads it before the PDF service runs.
        $record = $record->fresh();
        $record->load('teacher:id,name,position');

        $f = app(ClassRecordFooterBuilder::class)->build($record, $quarter);

        $this->assertNotSame('', $f['signatories'][1]['name'], 'AUH name must not depend on how the teacher was eager-loaded');
    }
}
