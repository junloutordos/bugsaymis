<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPermission;
use App\Models\Discipline\DisciplineCase;
use App\Models\Discipline\DisciplineIntervention;
use App\Models\Role;
use App\Models\User;
use App\Services\SCM\ScmDisciplineSource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class DisciplineCaseWorkflowTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use DatabaseTransactions;

    private function officer(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $u->fresh();
    }

    private function makeCase(User $filer, string $status = 'filed', int $studentId = 1): DisciplineCase
    {
        return DisciplineCase::create([
            'case_no' => 'DISC-TEST-' . uniqid(), 'student_id' => $studentId, 'filer_id' => $filer->id,
            'narrative' => 'x', 'status' => $status, 'date_filed' => now()->toDateString(),
        ]);
    }

    private function as(User $u)
    {
        return $this->withoutMiddleware(CheckPermission::class)->actingAs($u);
    }

    public function test_cancel_requires_a_reason(): void
    {
        $filer = User::factory()->create();
        $case = $this->makeCase($filer);

        $this->as($filer)->put(route('discipline.cases.cancel', $case->id), ['reason' => 'short'])
            ->assertSessionHasErrors('reason');
        $this->assertSame('filed', $case->fresh()->status);
    }

    public function test_filer_can_cancel_at_any_open_status_and_it_is_logged(): void
    {
        $filer = User::factory()->create();
        $case = $this->makeCase($filer, 'under_review');
        DisciplineIntervention::create([
            'discipline_case_id' => $case->id, 'intervention_type' => 'Counseling',
            'imposed_by' => $filer->id, 'imposed_at' => now(), 'status' => 'active',
        ]);

        $this->as($filer)->put(route('discipline.cases.cancel', $case->id), ['reason' => 'Filed against the wrong student.'])
            ->assertSessionHasNoErrors();

        $case->refresh();
        $this->assertSame('cancelled', $case->status);
        $this->assertSame($filer->id, $case->cancelled_by);
        $this->assertSame('Filed against the wrong student.', $case->cancel_reason);
        $this->assertDatabaseHas('discipline_case_remarks', ['discipline_case_id' => $case->id, 'type' => 'cancel', 'status_from' => 'under_review', 'status_to' => 'cancelled']);
        $this->assertSame('cancelled', $case->interventions()->first()->status);
    }

    public function test_unrelated_user_cannot_cancel(): void
    {
        $case = $this->makeCase(User::factory()->create());

        $this->as(User::factory()->create())->put(route('discipline.cases.cancel', $case->id), ['reason' => 'Not my case but cancelling.'])
            ->assertForbidden();
    }

    public function test_closed_case_cannot_be_cancelled(): void
    {
        $filer = User::factory()->create();
        $case = $this->makeCase($filer, 'resolved');

        $this->as($filer)->put(route('discipline.cases.cancel', $case->id), ['reason' => 'Trying to cancel closed.'])
            ->assertSessionHasErrors('status');
        $this->assertSame('resolved', $case->fresh()->status);
    }

    public function test_resolve_only_from_received_or_under_review_and_completes_interventions(): void
    {
        $officer = $this->officer();
        $filed = $this->makeCase($officer, 'filed');
        $this->as($officer)->put(route('discipline.cases.resolve', $filed->id), ['outcome' => 'resolved', 'resolution' => 'ok'])
            ->assertSessionHasErrors('status');

        $case = $this->makeCase($officer, 'received');
        DisciplineIntervention::create([
            'discipline_case_id' => $case->id, 'intervention_type' => 'Warning',
            'imposed_by' => $officer->id, 'imposed_at' => now(), 'status' => 'active',
        ]);
        $this->as($officer)->put(route('discipline.cases.resolve', $case->id), ['outcome' => 'resolved', 'resolution' => 'Settled with parents.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('resolved', $case->fresh()->status);
        $this->assertSame('completed', $case->interventions()->first()->status);
        $this->assertDatabaseHas('discipline_case_remarks', ['discipline_case_id' => $case->id, 'type' => 'resolve']);
    }

    public function test_reopen_then_resolve_again(): void
    {
        $officer = $this->officer();
        $case = $this->makeCase($officer, 'received');
        $this->as($officer)->put(route('discipline.cases.resolve', $case->id), ['outcome' => 'resolved', 'resolution' => 'First outcome.']);

        $this->as($officer)->put(route('discipline.cases.reopen', $case->id), ['reason' => 'New evidence came in.'])
            ->assertSessionHasNoErrors();
        $case->refresh();
        $this->assertSame('under_review', $case->status);
        $this->assertNull($case->resolved_at);
        $this->assertSame(1, $case->reopen_count);

        $this->as($officer)->put(route('discipline.cases.resolve', $case->id), ['outcome' => 'dismissed', 'resolution' => 'Unfounded.']);
        $this->assertSame('dismissed', $case->fresh()->status);
        $this->assertSame(3, $case->remarks()->count());
    }

    public function test_open_case_cannot_be_reopened(): void
    {
        $officer = $this->officer();
        $case = $this->makeCase($officer, 'received');

        $this->as($officer)->put(route('discipline.cases.reopen', $case->id), ['reason' => 'Not actually closed.'])
            ->assertSessionHasErrors('status');
    }

    public function test_remark_can_be_added_on_closed_case_and_visibility_filters_for_filer(): void
    {
        $officer = $this->officer();
        $filer = User::factory()->create();
        $case = $this->makeCase($filer, 'resolved');

        $this->as($officer)->post(route('discipline.cases.remarks.store', $case->id), ['body' => 'Internal note.', 'visible_to_filer' => false])
            ->assertSessionHasNoErrors();
        $this->as($officer)->post(route('discipline.cases.remarks.store', $case->id), ['body' => 'Shared note.', 'visible_to_filer' => true]);

        $this->assertSame(2, $case->remarks()->count());
        $this->assertSame(1, $case->remarks()->where('visible_to_filer', true)->count());
    }

    public function test_scm_excludes_cancelled_and_dismissed_cases(): void
    {
        $filer = User::factory()->create();
        $this->makeCase($filer, 'cancelled', 987001);
        $this->makeCase($filer, 'dismissed', 987001);
        $this->makeCase($filer, 'resolved', 987001);

        $src = app(ScmDisciplineSource::class);
        $start = now()->subMonth()->toDateString();
        $end = now()->addMonth()->toDateString();
        $rows = collect($src->casesFor([987001], $start, $end)[987001] ?? []);

        $this->assertCount(1, $rows);
        $this->assertSame('resolved', $rows->first()['status']);
    }

    public function test_non_filer_without_manage_cannot_view_case_or_pdf(): void
    {
        $case = $this->makeCase(User::factory()->create());
        $stranger = User::factory()->create();

        $this->as($stranger)->get(route('discipline.cases.show', $case->id))->assertForbidden();
        $this->as($stranger)->get(route('discipline.cases.pdf', $case->id))->assertForbidden();
    }
}
