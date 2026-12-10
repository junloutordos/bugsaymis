<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordIlaRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\IlaComplianceSummary;
use App\Models\FacultyLoading\Section;
use App\Models\Role;
use App\Models\User;
use App\Services\ClassRecord\IlaComplianceSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/** Summary of ILA Compliance (SWR-2026-0026): per-scholar math, ACIDAA → CID Chief → Campus Director chain. */
class IlaComplianceSummaryTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use \Tests\Feature\Delegation\Concerns\DelegationFixtures;
    use RefreshDatabase;

    private Section $section;
    private User $teacher;
    private User $acidaa;
    private User $cid;
    private User $director;
    private ClassRecord $record;
    private ClassRecordQuarter $quarter;
    private ClassRecordStudent $ana;
    private ClassRecordStudent $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();

        $this->section = $this->makeSection();
        $this->teacher = User::factory()->create();
        $this->record = $this->makeRecord($this->teacher, $this->section);
        $this->record->subject->update(['has_ilp' => true]);
        $this->quarter = $this->makeQuarter($this->record, 1);
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();
        $this->director = User::factory()->create();
        $this->director->roles()->attach(Role::firstOrCreate(['name' => 'OCD'])->id);

        $this->ana = $this->student('ABASOLO', 'Ana', 1);
        $this->ben = $this->student('BABATOGON', 'Ben', 2);
        foreach (['2025-09-01', '2025-09-02', '2025-09-03'] as $i => $date) {
            ClassRecordIlaDate::create(['class_record_quarter_id' => $this->quarter->id, 'date' => $date, 'sort_order' => $i + 1, 'is_auto_generated' => true]);
        }
        // Ana missed one ILA date; Ben has no explicit marks at all (assumed complied).
        ClassRecordIlaRecord::create([
            'class_record_ila_date_id' => ClassRecordIlaDate::first()->id,
            'class_record_student_id' => $this->ana->id, 'status' => 'non_compliant',
        ]);
    }

    private function student(string $family, string $given, int $seq): ClassRecordStudent
    {
        return ClassRecordStudent::create([
            'class_record_quarter_id' => $this->quarter->id, 'student_id' => 1000 + $seq,
            'family_name' => $family, 'given_name' => $given, 'sex' => 'M',
            'sequence_number' => $seq, 'is_active' => true,
        ]);
    }

    private function svc(): IlaComplianceSummaryService
    {
        return app(IlaComplianceSummaryService::class);
    }

    private function submit(User $user)
    {
        return $this->actingAs($user)->post('/class-records/ila-summary/submit', ['section_id' => $this->section->id, 'quarter' => 1]);
    }

    private function summary(): IlaComplianceSummary
    {
        return IlaComplianceSummary::where('section_id', $this->section->id)->where('quarter', 1)->firstOrFail();
    }

    private function inbox(User $user, string $action, array $body = [])
    {
        return $this->actingAs($user)->post("/inbox/ila_compliance_summaries/{$this->summary()->id}/{$action}", $body);
    }

    public function test_per_scholar_numbers_treat_blanks_as_compliant(): void
    {
        $data = $this->svc()->build($this->sy->id, $this->section->id, 1);

        $this->assertSame([['class_record_id' => $this->record->id, 'name' => 'Subject 1']], $data['subjects']);
        $this->assertSame([2, 3], $data['rows'][0]['cells'][0]);
        $this->assertSame(66.7, $data['rows'][0]['percentage']);
        $this->assertSame('Compliant', $data['rows'][0]['remark']);   // 66.7% >= 60% (SWR-2026-0031)
        $this->assertSame([3, 3], $data['rows'][1]['cells'][0]);
        $this->assertSame('Compliant', $data['rows'][1]['remark']);
        $this->assertSame(['students' => 2, 'compliant' => 2, 'noncompliant' => 0], $data['totals']);
    }

    public function test_sixty_percent_is_the_compliant_boundary(): void
    {
        // 5 ILA dates in total
        foreach (['2025-09-04', '2025-09-05'] as $i => $date) {
            ClassRecordIlaDate::create(['class_record_quarter_id' => $this->quarter->id, 'date' => $date, 'sort_order' => $i + 4, 'is_auto_generated' => true]);
        }
        $dates = ClassRecordIlaDate::where('class_record_quarter_id', $this->quarter->id)->orderBy('sort_order')->pluck('id');
        $miss = fn ($student, $ids) => collect($ids)->each(fn ($id) => ClassRecordIlaRecord::updateOrCreate(
            ['class_record_ila_date_id' => $id, 'class_record_student_id' => $student->id],
            ['status' => 'non_compliant'],
        ));
        $miss($this->ana, [$dates[0], $dates[1]]);              // 3/5 = 60.0% -> Compliant
        $miss($this->ben, [$dates[0], $dates[1], $dates[2]]);   // 2/5 = 40.0% -> Noncompliant

        $data = $this->svc()->build($this->sy->id, $this->section->id, 1);

        $this->assertSame(60.0, $data['rows'][0]['percentage']);
        $this->assertSame('Compliant', $data['rows'][0]['remark']);
        $this->assertSame(40.0, $data['rows'][1]['percentage']);
        $this->assertSame('Noncompliant', $data['rows'][1]['remark']);
        $this->assertSame(['students' => 2, 'compliant' => 1, 'noncompliant' => 1], $data['totals']);
    }

    public function test_subjects_without_an_ilp_are_left_out(): void
    {
        $this->record->subject->update(['has_ilp' => false]);

        $this->assertSame([], $this->svc()->build($this->sy->id, $this->section->id, 1)['subjects']);
        $this->submit($this->acidaa)->assertStatus(422);
    }

    public function test_only_the_acidaa_can_submit(): void
    {
        $this->submit($this->teacher)->assertForbidden();
        $this->submit($this->cid)->assertForbidden();
        $this->assertDatabaseCount('ila_compliance_summaries', 0);
    }

    public function test_full_chain_acidaa_then_cid_chief_then_campus_director(): void
    {
        $this->submit($this->acidaa)->assertRedirect();
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_CID, $this->summary()->status);

        // the wrong person cannot note it
        $this->inbox($this->director, 'approve')->assertForbidden();
        $this->inbox($this->cid, 'approve')->assertRedirect();
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_DIRECTOR, $this->summary()->status);

        $this->inbox($this->cid, 'approve')->assertForbidden();   // no authority at the Campus Director stage
        $this->inbox($this->director, 'approve')->assertRedirect();
        $this->assertSame(IlaComplianceSummary::STATUS_APPROVED, $this->summary()->status);
        $this->assertDatabaseCount('digital_signatures', 3);
    }

    private function cover(User $delegator, User $delegate): void
    {
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['ila_compliance_summaries']]);
        $r = $this->acceptedRequest($delegator, $delegate, ['starts' => now()->toDateString()]);
        app(\App\Services\Delegation\DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_delegates_cover_the_cid_chief_and_the_campus_director_signing_as_themselves(): void
    {
        $cidDelegate = $this->emp();
        $directorDelegate = $this->emp();
        $this->cover($this->cid, $cidDelegate);
        $this->cover($this->director, $directorDelegate);
        $this->submit($this->acidaa);

        $this->inbox($directorDelegate, 'approve')->assertForbidden();   // the director is not at the table yet
        $this->inbox($cidDelegate, 'approve');
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_DIRECTOR, $this->summary()->status);
        $this->assertSame($cidDelegate->id, (int) $this->summary()->cid_by_id);

        $this->inbox($cidDelegate, 'approve')->assertForbidden();        // the CID Chief's delegate has no say at the director stage
        $this->inbox($directorDelegate, 'approve');
        $this->assertSame(IlaComplianceSummary::STATUS_APPROVED, $this->summary()->status);
        $this->assertSame($directorDelegate->id, (int) $this->summary()->director_by_id);
        $this->assertSame(2, \App\Models\DelegationAction::count());
    }

    public function test_a_delegate_returns_it_to_the_acidaa(): void
    {
        $delegate = $this->emp();
        $this->cover($this->cid, $delegate);
        $this->submit($this->acidaa);

        $this->inbox($delegate, 'decline', ['reason' => 'Recheck Q1 Math']);

        $this->assertSame(IlaComplianceSummary::STATUS_DRAFT, $this->summary()->status);
        $this->assertSame(1, \App\Models\DelegationAction::where('action', 'declined')->count());
    }

    public function test_a_return_goes_back_to_the_acidaa_and_can_be_resubmitted(): void
    {
        $this->submit($this->acidaa);
        $this->inbox($this->cid, 'decline', ['reason' => 'Recheck Q1 Math'])->assertRedirect();

        $s = $this->summary();
        $this->assertSame(IlaComplianceSummary::STATUS_DRAFT, $s->status);
        $this->assertSame(2, $s->cycle);
        $this->assertNull($s->snapshot);

        $this->submit($this->acidaa)->assertRedirect();
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_CID, $this->summary()->status);
    }

    public function test_numbers_are_frozen_once_submitted(): void
    {
        $this->submit($this->acidaa);
        ClassRecordIlaRecord::where('class_record_student_id', $this->ana->id)->delete();

        $frozen = $this->svc()->dataFor($this->sy->id, $this->section->id, 1);
        $this->assertSame([2, 3], $frozen['rows'][0]['cells'][0]);
        $this->assertSame([3, 3], $this->svc()->build($this->sy->id, $this->section->id, 1)['rows'][0]['cells'][0]);
    }

    public function test_cid_chief_and_director_see_it_in_the_inbox_at_their_stage(): void
    {
        $this->submit($this->acidaa);

        $tabs = fn (User $u) => collect((new \App\Services\ApprovalInboxService($u))->getPendingItems())->firstWhere('type', 'ila_compliance_summaries');
        $this->assertNotNull($tabs($this->cid));
        $this->assertNull($tabs($this->director));
    }

    public function test_the_pdf_renders_for_the_acidaa(): void
    {
        $res = $this->actingAs($this->acidaa)->get("/class-records/ila-summary/pdf?section={$this->section->id}&quarter=1");

        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->actingAs($this->teacher)->get("/class-records/ila-summary/pdf?section={$this->section->id}&quarter=1")->assertForbidden();
    }
}
