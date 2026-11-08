<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use Tests\TestCase;

/**
 * Guard against "typed in the web UI but never printed": every key the
 * controlled-document editor exposes (the seeded content schema) must be
 * referenced by that document's print template, and every formatted-text field
 * must be a real key of its schema.
 */
class AlpFormCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_editable_document_field_is_printed_by_its_template(): void
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-COV', 'name' => 'Coverage Program', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
        app(AlpComplianceService::class)->seedDocuments($cycle);

        $views = (new ReflectionClass(AlpPdfService::class))->getConstant('DOCUMENT_VIEWS');
        $missing = [];

        foreach ($cycle->documents()->get() as $document) {
            $view = $views[$document->document_type] ?? null;
            if (! $view) {
                continue; // e.g. parent_consent prints per member
            }
            $source = file_get_contents(resource_path('views/'.str_replace('.', '/', $view).'.blade.php'));
            foreach (array_keys($document->content ?? []) as $key) {
                if (in_array($key, ['generated_from_system_records'], true)) {
                    continue; // marker for forms rendered from system records
                }
                if (! str_contains($source, "'{$key}'")) {
                    $missing[] = "{$document->document_type}.{$key}";
                }
            }
        }

        $this->assertSame([], $missing, 'Editable fields that no print template references: '.implode(', ', $missing));
    }

    public function test_rich_text_fields_exist_in_their_document_schema(): void
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-COV2', 'name' => 'Coverage Program', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
        app(AlpComplianceService::class)->seedDocuments($cycle);

        foreach (AlpComplianceService::RICH_FIELDS as $type => $fields) {
            $content = $cycle->documents()->where('document_type', $type)->firstOrFail()->content;
            foreach ($fields as $field) {
                $this->assertArrayHasKey($field, $content, "{$type}.{$field} is marked rich but is not an editable field");
            }
        }
    }
}
