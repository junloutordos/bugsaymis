<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\SubmissionRating\SubmissionRatingDocumentType;
use App\Models\SubmissionRating\SubmissionRatingReport as Report;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

/** Delegates cover the ACIDAA review and the CID Chief acknowledgement of a Submission Rating Report. */
class SubmissionRatingDelegationTest extends TestCase
{
    use AssumesSignerPin, BuildsClassRecordWorld, DelegationFixtures, RefreshDatabase;

    private User $head;
    private User $acidaa;
    private User $cid;
    private Report $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['submission_rating_reports']]);
        $this->head = User::factory()->create();
        $unit = AcademicUnit::create(['code' => 'JHS-T', 'name' => 'Test Unit', 'unit_type' => 'junior_high', 'school_year_id' => $this->sy->id, 'head_user_id' => $this->head->id, 'is_active' => true]);
        $type = SubmissionRatingDocumentType::create(['code' => 'TOS', 'name' => 'TOS', 'sort_order' => 1, 'is_active' => true]);
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();
        $this->report = Report::create([
            'school_year_id' => $this->sy->id, 'academic_unit_id' => $unit->id, 'document_type_id' => $type->id, 'quarter' => 1,
            'status' => Report::STATUS_AWAITING_ACIDAA, 'cycle' => 1, 'snapshot' => [], 'prepared_by_id' => $this->head->id, 'prepared_at' => now(),
        ]);
    }

    private function cover(User $delegator, ?User $delegate = null): User
    {
        $delegate ??= $this->emp();
        $r = $this->acceptedRequest($delegator, $delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);

        return $delegate;
    }

    public function test_delegates_review_and_acknowledge_as_themselves(): void
    {
        $acidaaDelegate = $this->cover($this->acidaa);
        $cidDelegate = $this->cover($this->cid);

        $this->actingAs($cidDelegate)->postJson("/inbox/submission_rating_reports/{$this->report->id}/approve")->assertForbidden();   // not at the CID stage yet
        $this->actingAs($acidaaDelegate)->postJson("/inbox/submission_rating_reports/{$this->report->id}/approve");
        $this->assertSame(Report::STATUS_AWAITING_CID, $this->report->fresh()->status);
        $this->assertSame($acidaaDelegate->id, (int) $this->report->fresh()->acidaa_by_id);

        $this->actingAs($acidaaDelegate)->postJson("/inbox/submission_rating_reports/{$this->report->id}/approve")->assertForbidden();
        $this->actingAs($cidDelegate)->postJson("/inbox/submission_rating_reports/{$this->report->id}/approve");
        $this->assertSame(Report::STATUS_ACKNOWLEDGED, $this->report->fresh()->status);
        $this->assertSame($cidDelegate->id, (int) $this->report->fresh()->cid_by_id);
        $this->assertSame(2, DelegationAction::count());
    }

    public function test_a_delegate_returns_it_to_the_unit_head(): void
    {
        $delegate = $this->cover($this->acidaa);

        $this->actingAs($delegate)->postJson("/inbox/submission_rating_reports/{$this->report->id}/decline", ['reason' => 'Rate the missing TOS']);

        $this->assertSame(Report::STATUS_DRAFT, $this->report->fresh()->status);
        $this->assertSame(1, DelegationAction::where('action', 'declined')->count());
    }

    public function test_the_preparer_cannot_sign_their_own_report_by_proxy(): void
    {
        $this->cover($this->acidaa, $this->head);

        $this->actingAs($this->head)->postJson("/inbox/submission_rating_reports/{$this->report->id}/approve")->assertForbidden();
        $this->assertSame(Report::STATUS_AWAITING_ACIDAA, $this->report->fresh()->status);
    }
}
