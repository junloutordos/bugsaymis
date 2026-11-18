<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Jobs\SendTeacherEvaluationRelease;
use App\Jobs\SendUnitHeadEvaluationRelease;
use App\Models\AuditLog;
use App\Models\TeacherEvaluation\Delivery;
use App\Models\TeacherEvaluation\Period;
use App\Services\TeacherEvaluation\DeliveryLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class DeliveryResendTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $teacher;
    private $auh;
    private $cid;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->period, [$this->teacher], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $this->cid = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
    }

    private function row(string $kind, string $status = 'failed'): Delivery
    {
        $recipient = $kind === 'teacher' ? $this->teacher : $this->auh;

        return app(DeliveryLog::class)->record($this->period->id, $recipient->id, $kind, 1, $status, $status === 'failed' ? 'smtp down' : null);
    }

    public function test_cid_can_list_deliveries_for_a_period(): void
    {
        $this->row('teacher', 'sent');
        $this->row('unit_head');

        $res = $this->actingAs($this->cid)->getJson(route('cid.teacher-evaluations.deliveries', $this->period->id));

        $res->assertOk()->assertJsonCount(2, 'data');
        $res->assertJsonFragment(['kind' => 'unit_head', 'email_status' => 'failed', 'recipient' => $this->auh->name]);
    }

    public function test_resend_redispatches_the_right_job_for_each_kind(): void
    {
        Bus::fake();
        $teacherRow = $this->row('teacher');
        $unitRow = $this->row('unit_head');

        $this->actingAs($this->cid)->postJson(route('cid.teacher-evaluations.deliveries.resend', [$this->period->id, $teacherRow->id]))->assertOk();
        $this->actingAs($this->cid)->postJson(route('cid.teacher-evaluations.deliveries.resend', [$this->period->id, $unitRow->id]))->assertOk();

        Bus::assertDispatched(SendTeacherEvaluationRelease::class, fn ($j) => $j->teacherId === $this->teacher->id);
        Bus::assertDispatched(SendUnitHeadEvaluationRelease::class, fn ($j) => $j->headId === $this->auh->id);
        $this->assertSame('queued', $teacherRow->fresh()->email_status);
    }

    public function test_resend_of_another_periods_row_is_404(): void
    {
        Bus::fake();
        $other = Period::create([
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id,
            'name' => 'Other', 'status' => 'finalized',
        ]);
        $row = app(DeliveryLog::class)->record($other->id, $this->teacher->id, 'teacher', 1, 'failed');

        $this->actingAs($this->cid)->postJson(route('cid.teacher-evaluations.deliveries.resend', [$this->period->id, $row->id]))->assertNotFound();
        Bus::assertNothingDispatched();
    }

    public function test_non_cid_user_gets_403_on_both_endpoints(): void
    {
        Bus::fake();
        $row = $this->row('teacher');

        $this->actingAs($this->auh)->getJson(route('cid.teacher-evaluations.deliveries', $this->period->id))->assertForbidden();
        $this->actingAs($this->auh)->postJson(route('cid.teacher-evaluations.deliveries.resend', [$this->period->id, $row->id]))->assertForbidden();
        Bus::assertNothingDispatched();
    }

    public function test_resend_is_audited(): void
    {
        Bus::fake();
        $row = $this->row('teacher');

        $this->actingAs($this->cid)->postJson(route('cid.teacher-evaluations.deliveries.resend', [$this->period->id, $row->id]))->assertOk();

        $this->assertTrue(AuditLog::where('action', 'teacher_eval.delivery.resend')->exists());
    }

    public function test_resend_reuses_the_rows_own_version(): void
    {
        Bus::fake();
        $row = app(DeliveryLog::class)->record($this->period->id, $this->auh->id, 'unit_head', 3, 'failed', 'x');

        $this->actingAs($this->cid)->postJson(route('cid.teacher-evaluations.deliveries.resend', [$this->period->id, $row->id]))->assertOk();

        Bus::assertDispatched(SendUnitHeadEvaluationRelease::class, fn ($j) => $j->version === 3);
    }
}
