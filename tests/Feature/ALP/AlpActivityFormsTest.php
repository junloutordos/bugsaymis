<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\Division;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\ALP\AlpActivityFormService;
use App\Services\ALP\AlpPdfService;
use App\Services\ALP\AlpReportSigningService;
use App\Services\ApprovalInboxService;
use App\Services\StudentSignature\OfficerFormSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

/** SWR-2026-0086 / 0087: the Activity Proposal (PSHS-00-F-DSA-01) and the Activity Report (PSHS-00-F-DSA-06). */
class AlpActivityFormsTest extends TestCase
{
    use AssumesSignerPin, MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private SchoolYear $sy;

    private AlpProgramCycle $cycle;

    private User $adviser;

    private User $coordinator;

    private User $acidsa;

    private Student $president;

    private AlpActivity $activity;

    /** @var array<string, User> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Carbon::setTestNow('2026-12-20 09:00:00');

        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-06', 'end_date' => '2027-05-10', 'is_current' => true, 'status' => 'active']);
        $this->adviser = $this->user(['alp.view', 'alp.advise']);
        $this->coordinator = $this->user(['alp.view']);
        $this->acidsa = $this->user(['alp.view']);
        $this->makeAcidsa($this->acidsa);

        $this->cycle = $this->alpCycle('Chess Club');
        $this->cycle->update(['adviser_id' => $this->adviser->id, 'coordinator_id' => $this->coordinator->id]);

        // The proponent: an active member who is the club's President, ready to sign.
        $this->president = $this->makeSigStudent(['lastname' => 'Reyes', 'firstname' => 'Ana', 'sex' => 'Female', 'student_email' => 'ana@crc.pshs.edu.ph']);
        app(StudentSignatureImageService::class)->store($this->president, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($this->president, '123456');
        RateLimiter::clear('student-signature-pin:'.$this->president->id);
        $membership = $this->alpMember($this->cycle, $this->president);
        AlpOfficer::create(['alp_program_cycle_id' => $this->cycle->id, 'alp_membership_id' => $membership->id, 'position' => 'President', 'is_president' => true, 'sort_order' => 0]);
        $boy = $this->alpMember($this->cycle, $this->makeSigStudent(['lastname' => 'Cruz', 'firstname' => 'Ben', 'sex' => 'Male', 'student_email' => 'ben@crc.pshs.edu.ph']));

        $this->activity = $this->cycle->activities()->create([
            'title' => 'Chess Tournament', 'activity_type' => 'regular', 'start_date' => '2026-12-10', 'end_date' => '2026-12-11', 'start_time' => '08:00', 'end_time' => '16:00',
            'venue' => 'Gym', 'status' => 'approved', 'prepared_by' => $this->adviser->id, 'learning_outcomes' => '<p>Think ahead</p>',
            'budget_amount' => 1500, 'risk_data' => ['hazards' => ['Slips'], 'controls' => ['Dry floor'], 'emergency_plan' => 'x', 'responsible_person' => 'Adviser'],
        ]);
        // created_at decides whether the proposal is required (activities planned from 2026-12-13 on).
        AlpActivity::whereKey($this->activity->id)->update(['created_at' => '2026-12-14 08:00:00']);
        $this->activity->refresh();

        foreach (['cid_chief' => 'CID Chief', 'accountant' => 'Accountant', 'budget_officer' => 'Budget Officer', 'fad_chief' => 'FAD Chief', 'campus_director' => 'OCD'] as $key => $role) {
            $this->staff[$key] = $this->user([], $role);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(array $permissions, ?string $roleName = null): User
    {
        $role = $roleName ? Role::firstOrCreate(['name' => $roleName]) : Role::create(['name' => 'Af'.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id]);
        }
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => Hash::make('123456')])->save();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function makeAcidsa(User $user): void
    {
        $term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-07-06', 'end_date' => '2026-12-18', 'is_current' => true]);
        $cat = DesignationCategory::firstOrCreate(['code' => 'SUPV'], ['name' => 'SUPV', 'is_active' => true]);
        $designation = Designation::firstOrCreate(['code' => 'ACIDSA'], ['designation_category_id' => $cat->id, 'name' => 'ACIDSA', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true]);
        $load = FacultyLoad::create(['user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id]);
        LoadAssignment::create(['faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'load_units' => 3, 'description' => 'ACIDSA', 'designation_id' => $designation->id]);
    }

    private function proposalData(array $override = []): array
    {
        return $override + [
            'category' => 'EC', 'title' => 'Chess Tournament',
            'rationale' => '<p>To sharpen minds.</p>', 'description' => '<p>A two-day tournament.</p>',
            'venue' => 'Gym', 'schedule' => 'December 10-11, 2026',
            'participants' => [['group' => 'ALP members', 'male' => 12, 'female' => 8, 'total' => 999]],
            'budget' => [['item' => 'Trophies', 'quantity' => 3, 'pshs' => 1000, 'other' => 500, 'remarks' => '', 'total' => 1]],
            'target_accomplishments' => '<p>Ten games each.</p>',
            'risks' => [['hazard' => 'Slips', 'impact' => 'Injury', 'mitigation' => 'Dry floor']],
        ];
    }

    private function saveForm(string $kind, array $data, string $status = 'draft', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->adviser)->postJson(route('alp.activity-forms.store', [$this->cycle->id, $this->activity->id, $kind]), ['status' => $status, 'data' => $data]);
    }

    private function proposal(): AlpReport
    {
        return AlpReport::where('report_type', 'activity_proposal')->firstOrFail();
    }

    private function signAsPresident(AlpReport $report): void
    {
        app(OfficerFormSigningService::class)->sign($this->president, $report->fresh(), 'president', '123456');
    }

    private function sign(User $user, AlpReport $report)
    {
        return app(AlpReportSigningService::class)->sign($report->fresh(), $user, '123456');
    }

    /** Walk the whole chain of a proposal that asks for money. */
    private function approveProposal(): AlpReport
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted')->assertOk();
        $report = $this->proposal();
        $this->signAsPresident($report);
        foreach ([$this->adviser, $this->coordinator, $this->staff['cid_chief'], $this->staff['accountant'], $this->staff['budget_officer'], $this->staff['fad_chief'], $this->staff['campus_director']] as $user) {
            $this->sign($user, $report);
        }

        return $report->fresh();
    }

    public function test_a_draft_proposal_is_numbered_and_its_totals_are_computed_by_the_server(): void
    {
        $this->saveForm('proposal', $this->proposalData())->assertOk()->assertJsonPath('status', 'draft');

        $report = $this->proposal();
        $this->assertSame('EC-2026-001-001', $report->form_no);
        $this->assertSame($this->activity->id, $report->alp_activity_id);
        $this->assertSame(20, $report->data['participants'][0]['total']);
        // MySQL JSON stores object keys in its own order, so compare as maps.
        $this->assertEquals(['male' => 12, 'female' => 8, 'total' => 20], $report->data['participant_totals']);
        $this->assertEquals(1500.0, $report->data['budget'][0]['total']);
        $this->assertEquals(['pshs' => 1000.0, 'other' => 500.0, 'total' => 1500.0], $report->data['budget_totals']);
        $this->assertTrue($report->data['funds_required']);
    }

    public function test_numbers_run_per_category_and_a_returned_proposal_sent_again_is_a_new_version(): void
    {
        $this->saveForm('proposal', $this->proposalData());
        $second = $this->cycle->activities()->create(['title' => 'Outreach', 'activity_type' => 'community_service', 'start_date' => '2026-12-22', 'end_date' => '2026-12-22', 'venue' => 'Town', 'status' => 'draft', 'prepared_by' => $this->adviser->id]);
        $this->actingAs($this->adviser)->postJson(route('alp.activity-forms.store', [$this->cycle->id, $second->id, 'proposal']), ['status' => 'draft', 'data' => $this->proposalData(['category' => 'CC'])])->assertOk();
        $this->assertSame('CC-2026-001-001', AlpReport::where('alp_activity_id', $second->id)->value('form_no'));

        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $report = $this->proposal();
        $report->update(['status' => 'returned']);
        $this->saveForm('proposal', $this->proposalData(), 'submitted');

        $this->assertSame('EC-2026-001-002', $report->fresh()->form_no);
    }

    public function test_the_chain_follows_the_printed_signature_blocks_and_skips_the_fund_certification_when_no_money_is_asked(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $signing = app(AlpReportSigningService::class);
        $this->assertSame(
            ['president', 'adviser', 'coordinator', 'cid_chief', 'accountant', 'budget_officer', 'fad_chief', 'campus_director'],
            array_column($signing->status($this->proposal()), 'stage')
        );

        $this->saveForm('proposal', $this->proposalData(['budget' => []]), 'submitted');
        $this->assertSame(['president', 'adviser', 'coordinator', 'cid_chief', 'campus_director'], array_column($signing->status($this->proposal()->fresh()), 'stage'));
    }

    public function test_submitting_needs_a_president_and_the_required_sections(): void
    {
        AlpOfficer::where('alp_program_cycle_id', $this->cycle->id)->delete();
        $this->saveForm('proposal', $this->proposalData(), 'submitted')->assertStatus(422)->assertJsonValidationErrors('status');

        $this->saveForm('proposal', $this->proposalData(['rationale' => '']), 'draft')->assertOk();
        AlpOfficer::create(['alp_program_cycle_id' => $this->cycle->id, 'alp_membership_id' => $this->cycle->memberships()->first()->id, 'position' => 'President', 'is_president' => true, 'sort_order' => 0]);
        $this->saveForm('proposal', $this->proposalData(['rationale' => '']), 'submitted')->assertStatus(422)->assertJsonValidationErrors('data.rationale');
    }

    public function test_signers_sign_in_order_the_president_first_and_everyone_else_waits(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $report = $this->proposal();
        $signing = app(AlpReportSigningService::class);

        $this->assertSame('president', $signing->nextStage($report)['stage']);
        $this->assertFalse($signing->canSign($report, $this->adviser));

        $this->signAsPresident($report);
        $this->assertSame('adviser', $signing->nextStage($report->fresh())['stage']);
        $this->assertFalse($signing->canSign($report->fresh(), $this->coordinator));
        $this->assertTrue($signing->canSign($report->fresh(), $this->adviser));
    }

    public function test_the_whole_chain_approves_the_proposal_and_it_prints_with_its_number_and_footer(): void
    {
        $report = $this->approveProposal();

        $this->assertSame('approved', $report->status);
        $html = app(AlpPdfService::class)->reportHtml($report);
        $this->assertStringContainsString('ACTIVITY PROPOSAL FORM', $html);
        $this->assertStringContainsString('EC-2026-001-001', $html);
        $this->assertStringContainsString('PSHS-00-F-DSA-01-Ver02-Rev2-03/05/22', $html);
        $this->assertStringContainsString('Certificate of Availability of Fund', $html);
        $this->assertStringContainsString('1,500.00', $html);
        $this->assertStringStartsWith('%PDF', app(AlpPdfService::class)->report($report));
    }

    public function test_a_proposal_that_asks_for_no_money_prints_the_certificate_as_not_applicable(): void
    {
        $this->saveForm('proposal', $this->proposalData(['budget' => []]), 'submitted');

        $html = app(AlpPdfService::class)->reportHtml($this->proposal());

        $this->assertStringContainsString('Not applicable (no funds required)', $html);
    }

    public function test_changing_a_proposal_after_signing_voids_the_signatures(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $report = $this->proposal();
        $this->signAsPresident($report);
        $this->sign($this->adviser, $report);

        $this->saveForm('proposal', $this->proposalData(['venue' => 'Auditorium']), 'submitted')->assertOk();

        $this->assertSame('president', app(AlpReportSigningService::class)->nextStage($report->fresh())['stage']);
    }

    public function test_once_the_coordinator_has_signed_the_form_is_locked(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $report = $this->proposal();
        $this->signAsPresident($report);
        $this->sign($this->adviser, $report);
        $this->sign($this->coordinator, $report);

        $this->saveForm('proposal', $this->proposalData(['venue' => 'Auditorium']), 'submitted')->assertStatus(422);
    }

    public function test_the_campus_director_signs_from_any_of_their_ocd_accounts(): void
    {
        $other = $this->user([], 'OCD');
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $report = $this->proposal();
        $this->signAsPresident($report);
        foreach ([$this->adviser, $this->coordinator, $this->staff['cid_chief'], $this->staff['accountant'], $this->staff['budget_officer'], $this->staff['fad_chief']] as $user) {
            $this->sign($user, $report);
        }
        $signing = app(AlpReportSigningService::class);

        $this->assertTrue($signing->canSign($report->fresh(), $other));
        $this->assertFalse($signing->canSign($report->fresh(), $this->user([], 'Faculty')));
        $this->sign($other, $report);
        $this->assertSame('approved', $report->fresh()->status);
    }

    public function test_the_cid_chief_is_not_the_dsa_chief_even_though_both_hold_the_role(): void
    {
        $role = Role::firstOrCreate(['name' => 'CID Chief']);
        $this->acidsa->roles()->attach($role->id);
        $division = Division::create(['division_name' => 'CID', 'division_chief_id' => $this->staff['cid_chief']->id, 'status' => 'active']);

        $holder = app(\App\Services\ALP\AlpAccessService::class)->cidChiefHolder();

        $this->assertSame($this->staff['cid_chief']->id, $holder->id);
        $this->assertNotNull($division);
    }

    public function test_the_activity_report_needs_an_approved_proposal_and_carries_its_number(): void
    {
        $report = ['title' => 'Chess Tournament', 'activity_date' => 'December 10-11, 2026', 'highlights' => '<p>Great turnout.</p>', 'accomplishments' => '<p>20 games.</p>', 'recommendations' => '<p>Repeat yearly.</p>'];
        $this->saveForm('report', $report, 'submitted')->assertStatus(422)->assertJsonValidationErrors('status');

        $this->approveProposal();
        $this->saveForm('report', $report, 'submitted')->assertOk();

        $ar = AlpReport::where('report_type', 'activity_report')->firstOrFail();
        $this->assertSame('EC-2026-001', $ar->form_no);
        $this->assertSame(['president', 'adviser', 'coordinator', 'acidsa'], array_column(app(AlpReportSigningService::class)->status($ar), 'stage'));

        $html = app(AlpPdfService::class)->reportHtml($ar);
        $this->assertStringContainsString('ACTIVITY REPORT FORM', $html);
        $this->assertStringContainsString('PSHS-00-F-DSA-06-Ver02-Rev0-02/01/20', $html);
        $this->assertStringContainsString('AR NO.', $html);
    }

    public function test_the_whole_activity_report_chain_ends_approved(): void
    {
        $this->approveProposal();
        $this->saveForm('report', ['title' => 'Chess Tournament', 'activity_date' => 'December 10-11, 2026', 'highlights' => 'a', 'accomplishments' => 'b', 'recommendations' => 'c'], 'submitted')->assertOk();
        $ar = AlpReport::where('report_type', 'activity_report')->firstOrFail();

        $this->signAsPresident($ar);
        foreach ([$this->adviser, $this->coordinator, $this->acidsa] as $user) {
            $this->sign($user, $ar);
        }

        $this->assertSame('approved', $ar->fresh()->status);
    }

    public function test_an_activity_cannot_be_completed_without_an_approved_proposal(): void
    {
        $admin = $this->user(['alp.view', 'alp.manage']);
        $url = route('alp.activities.action', [$this->cycle->id, $this->activity->id]);

        $this->actingAs($admin)->post($url, ['action' => 'complete'])->assertStatus(422);
        $this->assertSame('approved', $this->activity->fresh()->status);

        $this->approveProposal();
        $this->actingAs($admin)->post($url, ['action' => 'complete'])->assertSessionHasNoErrors();
        $this->assertSame('completed', $this->activity->fresh()->status);
    }

    public function test_activities_planned_before_the_rollout_can_still_be_completed(): void
    {
        AlpActivity::whereKey($this->activity->id)->update(['created_at' => '2026-12-01 08:00:00']);
        $admin = $this->user(['alp.view', 'alp.manage']);

        $this->actingAs($admin)->post(route('alp.activities.action', [$this->cycle->id, $this->activity->id]), ['action' => 'complete'])->assertSessionHasNoErrors();

        $this->assertSame('completed', $this->activity->fresh()->status);
    }

    public function test_an_activity_with_a_form_on_file_cannot_be_deleted(): void
    {
        $this->activity->update(['status' => 'draft']);
        $this->saveForm('proposal', $this->proposalData());

        $this->actingAs($this->adviser)->delete(route('alp.activities.destroy', [$this->cycle->id, $this->activity->id]))->assertStatus(422);

        $this->assertNotNull(AlpActivity::find($this->activity->id));
    }

    public function test_pictures_are_stored_under_the_club_and_foreign_files_are_dropped(): void
    {
        $this->approveProposal();
        $png = 'data:image/png;base64,'.base64_encode((function () {
            $img = imagecreatetruecolor(20, 20);
            ob_start();
            imagepng($img);

            return ob_get_clean();
        })());

        $fileId = $this->actingAs($this->adviser)->postJson(route('alp.activity-forms.photo', [$this->cycle->id, $this->activity->id]), ['photo_base64' => $png])->assertOk()->json('file_id');
        $foreign = app(\App\Services\ALP\AlpFileService::class)->encode('ALP/other/club/activity-forms/x.png');

        $this->saveForm('report', [
            'title' => 'T', 'activity_date' => 'D', 'highlights' => 'a', 'accomplishments' => 'b', 'recommendations' => 'c',
            'photos' => [['file_id' => $fileId, 'caption' => 'Winners'], ['file_id' => $foreign, 'caption' => 'Not ours']],
        ])->assertOk();

        $photos = AlpReport::where('report_type', 'activity_report')->firstOrFail()->data['photos'];
        $this->assertCount(1, $photos);
        $this->assertSame('Winners', $photos[0]['caption']);

        $this->actingAs($this->adviser)->postJson(route('alp.activity-forms.photo', [$this->cycle->id, $this->activity->id]), ['photo_base64' => 'data:application/pdf;base64,AAAA'])->assertStatus(422);
    }

    public function test_a_file_id_that_climbs_out_of_the_club_folder_is_never_attached_read_or_deleted(): void
    {
        $this->approveProposal();
        $files = app(\App\Services\ALP\AlpFileService::class);
        $folder = "ALP/{$this->cycle->school_year_id}/{$this->cycle->id}/activity-forms/";
        $secret = 'ALP/'.$this->cycle->school_year_id.'/999/finance/receipt.png';
        \Illuminate\Support\Facades\Storage::disk('s3')->put($secret, 'secret');
        $bad = [
            $files->encode($folder.'../../999/finance/receipt.png'),
            $files->encode($folder.'sub/dir.png'),
            $files->encode($folder."x\\y.png"),
            $files->encode($folder.'a..png'),
            $files->encode("ALP/{$this->cycle->school_year_id}/999/activity-forms/x.png"),
        ];

        $this->saveForm('report', ['title' => 'T', 'activity_date' => 'D', 'highlights' => 'a', 'accomplishments' => 'b', 'recommendations' => 'c',
            'photos' => array_map(fn ($id) => ['file_id' => $id, 'caption' => ''], $bad)])->assertOk();

        $this->assertSame([], AlpReport::where('report_type', 'activity_report')->firstOrFail()->data['photos']);
        foreach ($bad as $id) {
            $this->actingAs($this->adviser)->get(route('alp.activity-forms.photo.show', [$this->cycle->id, $id]))->assertNotFound();
        }
        $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('s3')->exists($secret));
    }

    public function test_the_student_president_sees_a_form_only_after_the_adviser_sends_it(): void
    {
        $this->saveForm('proposal', $this->proposalData());
        $forms = fn () => collect(app(OfficerFormSigningService::class)->formsFor($this->president))->where('title', 'Activity Proposal');
        $this->assertCount(0, $forms());

        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $this->assertCount(1, $forms());
        $this->assertTrue($forms()->first()['can_sign']);
    }

    public function test_activity_forms_stay_out_of_the_accreditation_signature_progress(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');

        $status = app(OfficerFormSigningService::class)->statusFor($this->cycle);

        $this->assertNotContains('Activity Proposal', array_column($status['forms'], 'title'));
    }

    public function test_the_inbox_shows_the_form_to_the_next_signer_with_its_number_and_activity(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $report = $this->proposal();
        $this->signAsPresident($report);
        $items = fn (User $user) => collect((new ApprovalInboxService($user, personal: true))->getPendingItems())->firstWhere('type', 'alp_reports')['items'] ?? [];

        $this->assertCount(1, $items($this->adviser));
        $this->assertCount(0, $items($this->coordinator));
        $this->assertStringContainsString('EC-2026-001-001', $items($this->adviser)[0]['reference_no']);
        $this->assertStringContainsString('Chess Tournament', $items($this->adviser)[0]['summary']);
        $this->assertSame(route('alp.activity-forms.pdf', $report->id), $items($this->adviser)[0]['view_url']);
    }

    public function test_a_signer_without_alp_access_can_open_the_pdf_and_a_stranger_cannot(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $report = $this->proposal();
        $this->signAsPresident($report);
        foreach ([$this->adviser, $this->coordinator] as $user) {
            $this->sign($user, $report);
        }

        // The CID Chief holds no ALP permission but is next in line.
        $this->actingAs($this->staff['cid_chief'])->get(route('alp.activity-forms.pdf', $report->id))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->user([], 'Faculty'))->get(route('alp.activity-forms.pdf', $report->id))->assertForbidden();
    }

    public function test_the_editor_starts_from_what_the_activity_plan_knows(): void
    {
        $data = $this->actingAs($this->adviser)->getJson(route('alp.activity-forms.show', [$this->cycle->id, $this->activity->id, 'proposal']))
            ->assertOk()->assertJsonPath('status', 'new')->json('data');

        $this->assertSame('Chess Tournament', $data['title']);
        $this->assertSame('Gym', $data['venue']);
        $this->assertEquals(['group' => 'ALP members', 'male' => 1, 'female' => 1], $data['participants'][0]);
        $this->assertSame(1500.0, (float) $data['budget'][0]['pshs']);
        $this->assertSame('Slips', $data['risks'][0]['hazard']);
        $this->assertSame('Dry floor', $data['risks'][0]['mitigation']);
        $this->assertSame(AlpActivityFormService::FORMS['activity_proposal']['code'], 'PSHS-00-F-DSA-01');
    }

    public function test_the_reports_register_lists_activity_forms_with_the_activity_title(): void
    {
        $this->saveForm('proposal', $this->proposalData(), 'submitted');
        $admin = $this->user(['alp.view', 'alp.manage']);

        $this->actingAs($admin)->get(route('alp.reports.index', 'activity_proposal'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('title', 'Activity Proposals')->where('rows.0.subject', 'Chess Tournament')->where('rows.0.period', 'EC-2026-001-001'));
    }
}
