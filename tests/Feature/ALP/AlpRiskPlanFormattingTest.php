<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpPdfService;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpRichText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ERR-2026-0209: DSA-32 printed long free-text answers as underlined one-line blanks (no paragraphs,
 * no alignment), lists printed their bullet apart from the text, and only one risk level could be set.
 */
class AlpRiskPlanFormattingTest extends TestCase
{
    use RefreshDatabase;

    private function riskDocument(array $content): \App\Models\ALP\AlpDocument
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Debate Circle', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $document = $cycle->documents()->where('document_type', 'risk_plan')->firstOrFail();
        $document->update(['content' => array_merge($document->content, $content)]);

        return $document->fresh();
    }

    public function test_safety_preparations_do_not_force_a_new_page(): void
    {
        $html = app(AlpPdfService::class)->documentHtml($this->riskDocument([]));

        $this->assertStringContainsString('IV. ALP Safety Preparations', $html);
        $this->assertStringNotContainsString('<div class="page-break"></div>', $html);
    }

    public function test_long_free_text_fields_are_rich_fields(): void
    {
        $rich = AlpComplianceService::RICH_FIELDS['risk_plan'];

        foreach (['venue_details', 'incident_person_responsible', 'incident_submit_to', 'participants_with_medical_needs'] as $field) {
            $this->assertContains($field, $rich);
        }
    }

    public function test_list_items_are_unwrapped_from_paragraphs_and_keep_alignment(): void
    {
        $this->assertSame(
            '<ul><li style="text-align:justify">Item one</li><li>Item two</li></ul>',
            AlpRichText::clean('<ul><li><p style="text-align: justify">Item one</p></li><li><p>Item two</p></li></ul>')
        );
        $this->assertSame(
            '<ol><li>First<br>Second</li></ol>',
            AlpRichText::clean('<ol><li><p>First</p><p>Second</p></li></ol>')
        );
    }

    public function test_long_answers_print_as_paragraphs_not_underlined_blanks(): void
    {
        $document = $this->riskDocument([
            'venue_details' => '<p style="text-align:justify">The Debate Circle meets in the Grade 10 Electron Classroom.</p>',
            'incident_person_responsible' => '<p>1. Club Adviser</p><p>2. Prime Minister</p>',
            'incident_submit_to' => 'Report to the adviser.',
        ]);

        $html = app(AlpPdfService::class)->documentHtml($document);

        $this->assertStringNotContainsString('<span class="fill">The Debate Circle', $html);
        $this->assertStringNotContainsString('<span class="fill"><div', $html);
        $this->assertStringContainsString('<p style="text-align:justify">The Debate Circle meets', $html);
        $this->assertStringContainsString('<p>1. Club Adviser</p><p>2. Prime Minister</p>', $html);
        $this->assertStringContainsString('<p>Report to the adviser.</p>', $html);
    }

    public function test_each_risk_row_prints_its_own_level(): void
    {
        $document = $this->riskDocument([
            'mitigations' => [
                ['risk' => '<p>Fall from stage</p>', 'mitigation' => '<p>Spotters</p>', 'level' => 'high'],
                ['risk' => '<p>Sore throat</p>', 'mitigation' => '<p>Water</p>', 'level' => 'low'],
                ['risk' => '<p>Legacy row</p>', 'mitigation' => '<p>None</p>'],
            ],
        ]);

        $html = app(AlpPdfService::class)->documentHtml($document);

        $this->assertStringContainsString('<th style="width:14%">Risk level</th>', $html);
        $this->assertMatchesRegularExpression('/Fall from stage.*?<td[^>]*>High<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/Sore throat.*?<td[^>]*>Low<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/Legacy row.*?<td[^>]*><\/td>\s*<\/tr>/s', $html);
    }

    public function test_default_mitigation_row_carries_a_level_key(): void
    {
        $document = $this->riskDocument([]);

        $this->assertArrayHasKey('level', $document->content['mitigations'][0]);
    }

    public function test_saving_keeps_a_valid_row_level_and_drops_an_invalid_one(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpManagerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        $document = $this->riskDocument([]);

        $this->actingAs($user)->put(route('alp.documents.update', [$document->cycle, $document]), [
            'status' => 'draft',
            'content' => ['mitigations' => [
                ['risk' => 'Fall', 'mitigation' => 'Spotters', 'level' => 'high'],
                ['risk' => 'Cough', 'mitigation' => 'Water', 'level' => 'bogus'],
            ]],
        ])->assertSessionHasNoErrors();

        $rows = $document->fresh()->content['mitigations'];
        $this->assertSame('high', $rows[0]['level']);
        $this->assertSame('', $rows[1]['level']);
        $this->assertSame('<p>Fall</p>', $rows[0]['risk']);
    }
}
