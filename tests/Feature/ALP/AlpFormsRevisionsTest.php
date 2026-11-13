<?php

namespace Tests\Feature\ALP;

use App\Console\Commands\ALP\BackfillAlpDocumentContentDefaults;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpNameFormatter;
use App\Services\ALP\AlpPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Coverage for the reviewer's "Suggested revisions" round on the QMS form
 * printing: signatory resolution (President / Registrar), landscape sheets for
 * DSA-27 and DSA-29, and the legacy Constitution/Risk Plan key migration.
 */
class AlpFormsRevisionsTest extends TestCase
{
    use RefreshDatabase;

    private function alpUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpManagerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function makeCycle(): AlpProgramCycle
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'The 13th Scholar', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
        app(AlpComplianceService::class)->seedDocuments($cycle);

        return $cycle->fresh();
    }

    private function addOfficer(AlpProgramCycle $cycle, string $lastname, string $position, int $sortOrder = 0, bool $isPresident = false): AlpOfficer
    {
        $studentId = (int) DB::table('students')->insertGetId(['lastname' => $lastname, 'firstname' => 'Test', 'sex' => 'Male']);
        $enrollment = StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $cycle->school_year_id, 'section_id' => null,
            'grade_level' => 10, 'enrollment_type' => 'returning', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
        $membership = AlpMembership::create([
            'alp_program_cycle_id' => $cycle->id, 'school_year_id' => $cycle->school_year_id, 'student_id' => $studentId,
            'student_enrollment_id' => $enrollment->id, 'status' => 'active', 'joined_at' => '2026-07-20',
        ]);

        return AlpOfficer::create([
            'alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id,
            'position' => $position, 'sort_order' => $sortOrder, 'is_president' => $isPresident,
        ]);
    }

    /**
     * ERR-2026-0190: officers certified before the Registrar remark existed have a null remark and a
     * "No processed academic standing record" snapshot; DSA-28 printed that note instead of the decision.
     */
    public function test_dsa_28_prints_the_registrars_decision_for_officers_saved_before_remarks_existed(): void
    {
        $cycle = $this->makeCycle();
        $snapshot = ['standing' => 'No processed academic standing record'];
        $this->addOfficer($cycle, 'Certified', 'Treasurer', 1)->update(['registrar_status' => 'certified', 'academic_standing_snapshot' => $snapshot]);
        $this->addOfficer($cycle, 'Returned', 'Auditor', 2)->update(['registrar_status' => 'returned', 'academic_standing_snapshot' => $snapshot]);
        $this->addOfficer($cycle, 'Waiting', 'Secretary', 3);

        $cycle = $cycle->fresh()->load(['program', 'schoolYear', 'officers.membership.student', 'officers.membership.enrollment.section']);
        $html = view('alp.forms.document-28', [
            'cycle' => $cycle, 'signatories' => [], 'signatureImages' => [], 'signatureDates' => [], 'sigFooter' => null,
            'formCode' => 'PSHS-00-F-DSA-28', 'document' => $cycle->documents()->where('document_type', 'officer_certification')->first(),
        ])->render();

        $this->assertStringContainsString('Verified—Eligible', $html);
        $this->assertStringContainsString('Verified—Ineligible', $html);
        $this->assertStringContainsString('Pending Verification', $html);
        $this->assertStringNotContainsString('No processed academic standing record', $html);
    }

    private function signatories(AlpProgramCycle $cycle): array
    {
        return app(AlpPdfService::class)->resolveSignatories($cycle->fresh());
    }

    public function test_flagged_officer_signs_as_president_even_without_a_president_title(): void
    {
        $cycle = $this->makeCycle();
        $this->addOfficer($cycle, 'Gilbero', 'EDITOR-IN-CHIEF', 0, true);
        $this->addOfficer($cycle, 'Yap', 'ASSISTANT EDITOR-IN-CHIEF (WRITING OPERATIONS)', 1);

        $this->assertSame('TEST GILBERO', $this->signatories($cycle)['president']);
    }

    public function test_president_falls_back_to_position_text_and_skips_vice_president(): void
    {
        $cycle = $this->makeCycle();
        $this->addOfficer($cycle, 'Vice', 'Vice-President', 0);
        $this->addOfficer($cycle, 'Prez', 'President', 1);

        $this->assertSame('TEST PREZ', $this->signatories($cycle)['president']);
    }

    public function test_president_is_null_when_no_flag_and_no_president_title(): void
    {
        $cycle = $this->makeCycle();
        $this->addOfficer($cycle, 'Gilbero', 'EDITOR-IN-CHIEF', 0);

        $this->assertNull($this->signatories($cycle)['president']);
    }

    public function test_registrar_falls_back_to_the_pinned_campus_registrar_when_nobody_has_certified(): void
    {
        $cycle = $this->makeCycle();
        $this->addOfficer($cycle, 'Gilbero', 'EDITOR-IN-CHIEF');
        User::factory()->create(['name' => 'Mallonga, Marife D.', 'email' => 'registrar@example.test', 'status' => 'active']);
        User::factory()->create(['name' => 'Otero, April Mae B.', 'email' => 'someone.else@example.test', 'status' => 'active']);
        config(['alp.registrar_email' => 'registrar@example.test']);

        $this->assertSame('MARIFE D. MALLONGA', $this->signatories($cycle)['registrar']);
    }

    public function test_certifying_registrar_takes_precedence_over_the_pinned_one(): void
    {
        $cycle = $this->makeCycle();
        $officer = $this->addOfficer($cycle, 'Gilbero', 'EDITOR-IN-CHIEF');
        $certifier = User::factory()->create(['name' => 'Otero, April Mae B.', 'status' => 'active']);
        User::factory()->create(['name' => 'Mallonga, Marife D.', 'email' => 'registrar@example.test', 'status' => 'active']);
        config(['alp.registrar_email' => 'registrar@example.test']);
        $officer->update(['registrar_status' => 'certified', 'certified_by' => $certifier->id, 'certified_at' => now()]);

        $this->assertSame('APRIL MAE B. OTERO', $this->signatories($cycle)['registrar']);
    }

    public function test_store_officer_keeps_a_single_president_per_cycle(): void
    {
        $user = $this->alpUser();
        $cycle = $this->makeCycle();
        $first = $this->addOfficer($cycle, 'Gilbero', 'EDITOR-IN-CHIEF', 0, true);
        $second = $this->addOfficer($cycle, 'Yap', 'Managing Editor', 1);

        $this->actingAs($user)->post(route('alp.officers.store', $cycle), [
            'membership_id' => $second->alp_membership_id, 'position' => 'Managing Editor', 'is_president' => true,
        ])->assertSessionHasNoErrors();

        $this->assertFalse($first->fresh()->is_president);
        $this->assertTrue($second->fresh()->is_president);
    }

    public function test_adviser_surname_is_title_cased_for_salutations(): void
    {
        $this->assertSame('Jenisan', AlpNameFormatter::surname('Jenisan, Armari Eljen E.'));
        $this->assertSame('Jenisan', AlpNameFormatter::surname('ARMARI ELJEN E. JENISAN'));
        $this->assertNull(AlpNameFormatter::surname(null));
    }

    public function test_officers_and_class_list_print_landscape_while_other_forms_stay_portrait(): void
    {
        $user = $this->alpUser();
        $cycle = $this->makeCycle();
        $this->addOfficer($cycle, 'Gilbero', 'EDITOR-IN-CHIEF');

        $expectLandscape = ['officers' => true, 'class_list' => true, 'officer_certification' => false, 'calendar' => false, 'application' => false];
        foreach ($cycle->documents as $document) {
            if (! isset($expectLandscape[$document->document_type])) {
                continue;
            }
            $pdf = $this->actingAs($user)->get(route('alp.documents.pdf', [$cycle, $document]))->assertOk()->getContent();
            $this->assertSame($expectLandscape[$document->document_type], $this->hasLandscapePage($pdf), $document->document_type);
        }
    }

    public function test_package_switches_orientation_only_for_the_landscape_forms(): void
    {
        $user = $this->alpUser();
        $cycle = $this->makeCycle();
        $this->addOfficer($cycle, 'Gilbero', 'EDITOR-IN-CHIEF');

        $pdf = $this->actingAs($user)->get(route('alp.cycles.package', $cycle))->assertOk()->getContent();

        [$portrait, $landscape] = $this->countPageOrientations($pdf);
        $this->assertGreaterThan(0, $landscape, 'officers / class list must be landscape inside the package');
        $this->assertGreaterThan($landscape, $portrait, 'the remaining forms and cover stay portrait');
    }

    public function test_legacy_constitution_values_move_onto_the_new_keys(): void
    {
        [$content, $notes] = BackfillAlpDocumentContentDefaults::migrateLegacyKeys('constitution', [
            'preamble' => 'We, the scholars...',
            'name_and_logo' => 'The 13th Scholar', 'mission' => 'Mission text', 'objectives' => ['One', 'Two'],
            'rights' => 'All rights text', 'amendments' => 'Legacy amendments',
            'a1_name_and_logo' => '', 'a1_mission' => '', 'a1_objectives' => [], 'a3_equal_opportunity' => '',
            'a6_amendments' => 'Already customised',
        ]);

        $this->assertSame('The 13th Scholar', $content['a1_name_and_logo']);
        $this->assertSame('Mission text', $content['a1_mission']);
        $this->assertSame(['One', 'Two'], $content['a1_objectives']);
        $this->assertSame('All rights text', $content['a3_equal_opportunity']);
        $this->assertSame('We, the scholars...', $content['preamble']);
        $this->assertArrayNotHasKey('name_and_logo', $content);
        $this->assertArrayNotHasKey('rights', $content);
        // A differing non-empty value already on the new key is never overwritten; the legacy value is kept.
        $this->assertSame('Already customised', $content['a6_amendments']);
        $this->assertSame('Legacy amendments', $content['amendments']);
        $this->assertNotEmpty(array_filter($notes, fn ($n) => str_contains($n, 'amendments kept')));
    }

    public function test_legacy_risk_plan_values_move_onto_the_new_keys(): void
    {
        [$content] = BackfillAlpDocumentContentDefaults::migrateLegacyKeys('risk_plan', [
            'background' => 'Publish the school paper', 'incident_procedure' => 'Tell the adviser',
            'nature_and_purpose' => '', 'incident_submit_to' => '',
        ]);

        $this->assertSame('Publish the school paper', $content['nature_and_purpose']);
        $this->assertSame('Tell the adviser', $content['incident_submit_to']);
        $this->assertArrayNotHasKey('background', $content);
        $this->assertArrayNotHasKey('incident_procedure', $content);
    }

    public function test_backfill_command_migrates_a_legacy_row_and_dry_run_changes_nothing(): void
    {
        $cycle = $this->makeCycle();
        $document = $cycle->documents->firstWhere('document_type', 'constitution');
        $document->update(['content' => ['preamble' => '', 'name_and_logo' => 'The 13th Scholar', 'no_hazing_provision' => true]]);

        $this->artisan('alp:backfill-document-defaults', ['--dry-run' => true])->assertSuccessful();
        $this->assertArrayHasKey('name_and_logo', $document->fresh()->content);

        $this->artisan('alp:backfill-document-defaults')->assertSuccessful();
        $migrated = $document->fresh()->content;
        $this->assertSame('The 13th Scholar', $migrated['a1_name_and_logo']);
        $this->assertArrayNotHasKey('name_and_logo', $migrated);
    }

    private function countPageOrientations(string $pdf): array
    {
        preg_match_all('#/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]#', $pdf, $m, PREG_SET_ORDER);
        $portrait = $landscape = 0;
        foreach ($m as [, $w, $h]) {
            ((float) $w > (float) $h) ? $landscape++ : $portrait++;
        }

        return [$portrait, $landscape];
    }

    private function hasLandscapePage(string $pdf): bool
    {
        return $this->countPageOrientations($pdf)[1] > 0;
    }
}
