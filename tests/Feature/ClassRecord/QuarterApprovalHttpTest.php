<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalHttpTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_full_http_flow(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))
            ->assertOk()->assertJsonPath('approval.status', 'awaiting_auh');
        $a = Approval::first();

        $this->actingAs($cid)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertForbidden();
        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertOk();

        $this->assertSame('approved', $a->fresh()->status);
    }

    public function test_return_requires_reason(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();
        $a = Approval::first();

        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.return', $a->id), [])->assertStatus(422);
        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.return', $a->id), ['reason' => 'Incomplete'])->assertOk();
        $this->assertSame('returned', $a->fresh()->status);
    }

    public function test_cancel_unlock_request_and_emergency_unlock_endpoints(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $admin = $this->adminUser();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 2]))->assertOk();
        $q2 = Approval::first();
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.cancel', $q2->id))->assertOk();
        $this->assertSame('cancelled', $q2->fresh()->status);

        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();
        $a = Approval::where('quarter', 1)->first();
        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertOk();

        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.request-unlock', [$record->id, 1]), [])->assertStatus(422);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.request-unlock', [$record->id, 1]), ['reason' => 'Fix a score'])
            ->assertOk()->assertJsonPath('approval.type', 'unlock');

        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.emergency-unlock', [$record->id, 1]), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($admin)->postJson(route('class-records.quarters.approval.emergency-unlock', [$record->id, 1]), ['reason' => 'Deadline'])->assertOk();
    }

    public function test_reassign_endpoint_is_admin_only(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();
        $a = Approval::first();
        $other = User::factory()->create();

        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.reassign', $a->id), ['stage' => 'auh', 'user_id' => $other->id])->assertForbidden();
        $this->actingAs($this->adminUser())->postJson(route('class-records.quarters.approval.reassign', $a->id), ['stage' => 'auh', 'user_id' => $other->id])->assertOk();
        $this->assertSame($other->id, (int) $a->fresh()->auh_user_id);
    }

    public function test_wrong_pin_is_a_422_with_pin_error(): void
    {
        $teacher = User::factory()->create();
        $teacher->forceFill(['signature_pin' => '123456'])->save();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher->fresh())->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]), ['pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
    }

    public function test_page_receives_the_panel_prop(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->get(route('class-records.page.show', $record->id))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->has('panel.quarters.1.state')->where('panel.quarters.1.state', 'draft')
                ->where('panel.quarters.1.can_submit', true)
                ->where('panel.quarters.2.is_locked', false));
    }

    public function test_panel_reflects_review_state_timeline_and_the_viewers_stage(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();

        $this->actingAs($auh)->get(route('class-records.page.show', $record->id))
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('panel.quarters.1.state', 'awaiting_auh')
                ->where('panel.quarters.1.acting_stage', 'auh')
                ->where('panel.quarters.1.can_submit', false)
                ->where('panel.quarters.1.timeline.0.state', 'done')
                ->where('panel.quarters.1.timeline.1.state', 'current')
                ->where('panel.quarters.1.timeline.2.state', 'skipped'));
    }

    public function test_panel_stats_count_students_assessments_and_entered_scores(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);
        $studentIds = [];
        foreach ([1, 2] as $n) {
            $sid = \Illuminate\Support\Facades\DB::table('students')->insertGetId([
                'pisaysystemID' => 'PS'.str_pad((string) mt_rand(1, 999999999), 9, '0', STR_PAD_LEFT),
                'lastname' => "Cruz{$n}", 'firstname' => 'Juan', 'sex' => 'M',
            ]);
            $studentIds[] = \App\Models\ClassRecord\ClassRecordStudent::create([
                'class_record_quarter_id' => $quarter->id, 'student_id' => $sid,
                'family_name' => "Cruz{$n}", 'given_name' => 'Juan', 'sequence_number' => $n, 'is_active' => true,
            ])->id;
        }
        $assessment = \App\Models\ClassRecord\ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'assessment_number' => 1, 'title' => 'Quiz 1', 'max_score' => 10, 'sort_order' => 1,
        ]);
        \App\Models\ClassRecord\ClassRecordScore::create(['class_record_student_id' => $studentIds[0], 'class_record_assessment_id' => $assessment->id, 'score' => 8]);

        $this->actingAs($teacher)->get(route('class-records.page.show', $record->id))
            ->assertInertia(fn ($p) => $p
                ->where('panel.quarters.1.stats.enrolled', 2)
                ->where('panel.quarters.1.stats.assessments', 1)
                ->where('panel.quarters.1.stats.expected_scores', 2)
                ->where('panel.quarters.1.stats.entered_scores', 1)
                ->where('panel.quarters.1.stats.completeness_pct', 50)
                ->where('panel.quarters.2.stats.enrolled', 0));
    }

    public function test_list_page_gives_each_record_its_four_quarter_states(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 3]))->assertOk();
        $q3 = Approval::where('quarter', 3)->first();
        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.return', $q3->id), ['reason' => 'Fix'])->assertOk();

        $this->actingAs($teacher)->get(route('class-records.page.index'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('classRecords.data.0.quarter_states.1', 'awaiting_auh')
                ->where('classRecords.data.0.quarter_states.2', 'draft')
                ->where('classRecords.data.0.quarter_states.3', 'returned')
                ->where('classRecords.data.0.quarter_states.4', 'draft'));
    }

    public function test_list_page_state_lookup_does_not_grow_with_the_number_of_records(): void
    {
        $teacher = User::factory()->create();
        $this->makeRecord($teacher);
        $this->actingAs($teacher)->get(route('class-records.page.index'))->assertOk();   // warm the cached shared props
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->actingAs($teacher)->get(route('class-records.page.index'))->assertOk();
        $few = collect(\Illuminate\Support\Facades\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'class_record_quarter_approvals'))->count();

        for ($i = 0; $i < 5; $i++) {
            $this->makeRecord($teacher);
        }
        \Illuminate\Support\Facades\DB::flushQueryLog();
        $this->actingAs($teacher)->get(route('class-records.page.index'))->assertOk();
        $many = collect(\Illuminate\Support\Facades\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'class_record_quarter_approvals'))->count();

        $this->assertSame($few, $many);
    }

    public function test_admin_gets_reassign_options_for_a_stuck_stage_and_others_do_not(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();

        $this->actingAs($this->adminUser())->get(route('class-records.page.show', $record->id))
            ->assertInertia(fn ($p) => $p
                ->where('panel.quarters.1.can_reassign', true)
                ->where('panel.quarters.1.reassign_stage', 'auh')
                ->where('panel.quarters.1.reassign_candidates', fn ($c) => collect($c)->pluck('id')->contains($auh->id)));

        $this->actingAs($auh)->get(route('class-records.page.show', $record->id))
            ->assertInertia(fn ($p) => $p
                ->where('panel.quarters.1.can_reassign', false)
                ->where('panel.quarters.1.reassign_candidates', []));
    }

    public function test_old_manual_lock_endpoint_is_gone_and_unlock_is_admin_emergency_only(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        $this->actingAs($teacher)->postJson(route('class-records.quarters.lock', [$record->id, 1]))->assertStatus(410);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.unlock', [$record->id, 1]))->assertForbidden();
    }

    public function test_progress_summary_reports_real_quarter_progress(): void
    {
        $svc = app(\App\Services\ClassRecord\QuarterApprovalService::class);
        $d = 'draft';
        $cases = [
            'nothing submitted' => [[1 => $d, 2 => $d, 3 => $d, 4 => $d], 'draft', 'Draft', null],
            'only Q1 approved' => [[1 => 'approved', 2 => $d, 3 => $d, 4 => $d], 'draft', 'Q1 Approved', null],
            'Q1 and Q2 approved' => [[1 => 'approved', 2 => 'approved', 3 => $d, 4 => $d], 'draft', 'Q1–Q2 Approved', null],
            'Q1 and Q3 approved' => [[1 => 'approved', 2 => $d, 3 => 'approved', 4 => $d], 'draft', 'Q1, Q3 Approved', null],
            'Q2 in review, Q1 approved' => [[1 => 'approved', 2 => 'awaiting_cid', 3 => $d, 4 => $d], 'submitted', 'Q2 In review', 'Q1 approved'],
            'Q3 returned' => [[1 => 'approved', 2 => $d, 3 => 'returned', 4 => $d], 'draft', 'Q3 Returned', 'Q1 approved'],
            'Q1 unlock requested' => [[1 => 'unlock_pending', 2 => $d, 3 => $d, 4 => $d], 'draft', 'Q1 Unlock requested', null],
            'Q1 reopened' => [[1 => 'reopened', 2 => $d, 3 => $d, 4 => $d], 'draft', 'Q1 Reopened', null],
            'all approved' => [[1 => 'approved', 2 => 'approved', 3 => 'approved', 4 => 'approved'], 'checked', 'Checked ✓', null],
            'archived' => [[1 => 'approved', 2 => $d, 3 => $d, 4 => $d], 'archived', 'Archived', null],
        ];

        foreach ($cases as $name => [$states, $stored, $label, $note]) {
            $out = $svc->progressSummary($states, $stored);
            $this->assertSame($label, $out['label'], $name);
            $this->assertSame($note, $out['note'], $name);
        }
    }

    public function test_list_page_progress_filters_use_quarter_progress_not_stored_status(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $idle = $this->makeRecord($teacher);
        $busy = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$busy->id, 1]))->assertOk();

        $ids = fn (string $status) => collect($this->actingAs($teacher)->get(route('class-records.page.index', ['status' => $status]))
            ->assertOk()->viewData('page')['props']['classRecords']['data'])->pluck('id')->all();

        $this->assertSame([$idle->id], $ids('draft'));
        $this->assertSame([$busy->id], $ids('in_review'));
        $this->assertSame([$busy->id], $ids('submitted'));   // legacy filter value
        $this->assertSame([], $ids('checked'));

        $this->actingAs($teacher)->get(route('class-records.page.index'))
            ->assertInertia(fn ($p) => $p->where('classRecords.data.0.progress.key', fn ($k) => in_array($k, ['draft', 'in_review'], true)));
    }
}
