<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** DSA-25 (Constitution): no forced page break; long sections may split; signatures stay together with the end of Article VI. */
class AlpConstitutionPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function constitution(int $paragraphs): array
    {
        $sy = SchoolYear::firstOrCreate(['name' => '2026-2027'], ['start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Reading Recovery Program', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $document = $cycle->fresh()->documents->firstWhere('document_type', 'constitution');
        $text = '<p>'.implode('</p><p>', array_fill(0, $paragraphs, 'Members shall observe the rules of the organization, attend scheduled meetings, and uphold the values of the school at all times.')).'</p>';
        $content = [];
        foreach (['preamble', 'a1_name_and_logo', 'a1_purpose_rationale', 'a1_mission', 'a2_eligibility', 'a2_active_members', 'a2_termination', 'a3_equal_opportunity', 'a3_right_to_petition', 'a4_members_board', 'a4_role_board', 'a4_appointment_procedure', 'a4_adviser_duties', 'a5_schedule', 'a5_meeting_process', 'a5_absenteeism', 'a6_amendments'] as $key) {
            $content[$key] = $text;
        }
        $document->update(['content' => $content]);

        return [$cycle->fresh(), $document->fresh()];
    }

    public function test_article_iv_no_longer_forces_a_new_page_and_signatures_are_kept_together(): void
    {
        [, $document] = $this->constitution(1);

        $html = app(AlpPdfService::class)->documentHtml($document);

        $this->assertStringNotContainsString('<div class="page-break"></div>', $html);
        $this->assertStringContainsString('class="constitution"', $html);
        // Article VI opens the keep-together block, and the signatures sit inside it.
        $keep = strpos($html, 'class="sig-keep');
        $this->assertNotFalse($keep);
        $this->assertLessThan(strpos($html, 'Article VI.'), $keep);
        $this->assertGreaterThan(strpos($html, 'Article VI.'), strpos($html, 'Prepared by:'));
    }

    public function test_short_and_long_constitutions_render_and_long_ones_span_pages(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpManagerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $pages = [];
        foreach ([1, 14] as $paragraphs) {
            [$cycle, $document] = $this->constitution($paragraphs);
            $response = $this->actingAs($user)->get(route('alp.documents.pdf', [$cycle, $document]));
            $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $pdf = $response->getContent();
            $pages[$paragraphs] = preg_match_all('#/Type\s*/Page[^s]#', $pdf);
            if ($dir = getenv('ALP_DUMP_DIR')) {
                file_put_contents($dir."/dsa25-{$paragraphs}.pdf", $pdf);
            }
            \App\Models\ALP\AlpProgramCycle::query()->delete();
        }

        $this->assertGreaterThan($pages[1], $pages[14]);
    }
}
