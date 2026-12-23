<?php

namespace Tests\Feature\AMS;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityEvaluation;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivitySpeaker;
use App\Models\AMS\ActivitySpeakerEvaluation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Exports\AMS\MonitorEvaluationExport;
use App\Services\AMS\ActivityEvaluationExportService;
use App\Services\AMS\ActivityEvaluationSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SWR-2026-0007 — in-house activities flagged has_speakers: participants submit
 * the in-house survey plus one HRU-31 speaker form per speaker, in one POST.
 */
class InHouseSpeakerEvaluationTest extends TestCase
{
    use RefreshDatabase;

    // ── Activity form ───────────────────────────────────────────────────────

    public function test_in_house_activity_can_be_created_with_invited_speakers(): void
    {
        $owner = $this->userWithPermission('activities.manage');

        $this->actingAs($owner)
            ->post(route('ams.activities.store'), $this->activityPayload([
                'has_speakers' => true,
                'speakers' => [['name' => 'Dr. Guest', 'designation' => 'Professor', 'topic' => 'Robotics']],
            ]))
            ->assertSessionHasNoErrors();

        $activity = Activity::firstOrFail();
        $this->assertTrue($activity->has_speakers);
        $this->assertSame(Activity::TYPE_IN_HOUSE, $activity->activity_type);
        $this->assertSame(['Dr. Guest'], $activity->speakers()->pluck('name')->all());
    }

    public function test_has_speakers_requires_at_least_one_speaker(): void
    {
        $owner = $this->userWithPermission('activities.manage');

        $this->actingAs($owner)
            ->post(route('ams.activities.store'), $this->activityPayload(['has_speakers' => true, 'speakers' => []]))
            ->assertSessionHasErrors('speakers');

        $this->assertDatabaseCount('ams_activities', 0);
    }

    public function test_speakers_are_ignored_when_in_house_activity_has_none_flagged(): void
    {
        $owner = $this->userWithPermission('activities.manage');

        $this->actingAs($owner)
            ->post(route('ams.activities.store'), $this->activityPayload([
                'has_speakers' => false,
                'speakers' => [['name' => 'Ignored']],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertFalse(Activity::firstOrFail()->has_speakers);
        $this->assertDatabaseCount('ams_activity_speakers', 0);
    }

    public function test_speakers_with_submitted_evaluations_cannot_be_removed(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity, $speaker] = $this->activityWithSpeaker($owner);
        $this->submitSpeakerEvaluationRow($activity, $speaker);

        $this->actingAs($owner)
            ->post(route('ams.activities.update', $activity), $this->activityPayload(['has_speakers' => false]))
            ->assertSessionHasErrors('has_speakers');

        $this->assertDatabaseCount('ams_activity_speakers', 1);
        $this->assertTrue($activity->fresh()->has_speakers);
    }

    // ── Evaluation form ─────────────────────────────────────────────────────

    public function test_evaluation_page_lists_speakers_for_flagged_in_house_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity] = $this->activityWithSpeaker($owner);
        $hash = $this->participantHash($activity);

        $this->get(route('ams.activities.evaluate.show', [$activity, $hash]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('AMS/Evaluate')
                ->has('speakers', 1)
                ->where('speakers.0.name', 'Dr. Guest'));
    }

    public function test_evaluation_page_has_no_speakers_for_plain_in_house_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $hash = $this->participantHash($activity);

        $this->get(route('ams.activities.evaluate.show', [$activity, $hash]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('AMS/Evaluate')->has('speakers', 0));
    }

    public function test_participant_submits_in_house_survey_and_speaker_form_together(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity, $speaker] = $this->activityWithSpeaker($owner);
        $hash = $this->participantHash($activity);

        $this->post(route('ams.activities.evaluate.store', [$activity, $hash]), $this->surveyPayload([
            'speakers' => [$this->speakerAnswers($speaker)],
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('ams_activity_evaluations', 1);
        $this->assertDatabaseHas('ams_activity_speaker_evaluations', [
            'activity_id' => $activity->id,
            'speaker_id' => $speaker->id,
            'participant_type' => 'employee',
        ]);
    }

    public function test_missing_speaker_answers_reject_the_whole_submission(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity] = $this->activityWithSpeaker($owner);
        $hash = $this->participantHash($activity);

        $this->post(route('ams.activities.evaluate.store', [$activity, $hash]), $this->surveyPayload())
            ->assertSessionHasErrors('speakers');

        $this->assertDatabaseCount('ams_activity_evaluations', 0);
        $this->assertDatabaseCount('ams_activity_speaker_evaluations', 0);
    }

    public function test_plain_in_house_activity_still_needs_no_speaker_answers(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $hash = $this->participantHash($activity);

        $this->post(route('ams.activities.evaluate.store', [$activity, $hash]), $this->surveyPayload())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('ams_activity_evaluations', 1);
        $this->assertDatabaseCount('ams_activity_speaker_evaluations', 0);
    }

    public function test_walk_in_submits_survey_and_speaker_form_together(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity, $speaker] = $this->activityWithSpeaker($owner);

        $this->post(route('ams.activities.evaluate.walkin.store', [$activity, $activity->qr_token]), $this->surveyPayload([
            'sex' => 'female',
            'speakers' => [$this->speakerAnswers($speaker)],
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('ams_activity_evaluations', ['activity_id' => $activity->id, 'participant_type' => 'walkin']);
        $this->assertDatabaseHas('ams_activity_speaker_evaluations', ['speaker_id' => $speaker->id, 'participant_type' => 'walkin']);
    }

    public function test_speaker_of_another_activity_is_rejected(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity] = $this->activityWithSpeaker($owner);
        [, $foreignSpeaker] = $this->activityWithSpeaker($owner);
        $hash = $this->participantHash($activity);

        $this->post(route('ams.activities.evaluate.store', [$activity, $hash]), $this->surveyPayload([
            'speakers' => [$this->speakerAnswers($foreignSpeaker)],
        ]))->assertSessionHasErrors('speakers.0.speaker_id');

        $this->assertDatabaseCount('ams_activity_evaluations', 0);
    }

    // ── Results ─────────────────────────────────────────────────────────────

    public function test_summary_includes_speaker_results_for_flagged_in_house_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity, $speaker] = $this->activityWithSpeaker($owner);
        $hash = $this->participantHash($activity);

        $this->post(route('ams.activities.evaluate.store', [$activity, $hash]), $this->surveyPayload([
            'speakers' => [$this->speakerAnswers($speaker)],
        ]))->assertSessionHasNoErrors();

        $summary = app(ActivityEvaluationSummaryService::class)->build($activity->fresh());

        $this->assertSame('in_house', $summary['type']);
        $this->assertSame(1, $summary['count']);
        $this->assertCount(1, $summary['speakers']);
        $this->assertSame(1, $summary['speakers'][0]['count']);
    }

    public function test_summary_has_no_speaker_blocks_for_plain_in_house_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        ActivityEvaluation::create(array_merge($this->surveyPayload(), [
            'activity_id' => $activity->id, 'participant_type' => 'walkin', 'participant_id' => null,
        ]));

        $summary = app(ActivityEvaluationSummaryService::class)->build($activity->fresh());

        $this->assertSame([], $summary['speakers']);
    }

    // ── Bulk Monitor export ─────────────────────────────────────────────────

    public function test_bulk_export_has_speaker_sheets_with_averages_for_flagged_in_house_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$activity, $speaker] = $this->activityWithSpeaker($owner);
        $hash = $this->participantHash($activity);
        $this->post(route('ams.activities.evaluate.store', [$activity, $hash]), $this->surveyPayload([
            'speakers' => [$this->speakerAnswers($speaker)],
        ]))->assertSessionHasNoErrors();

        $data = app(ActivityEvaluationExportService::class)->bulkData(collect([$activity->fresh()]));

        $this->assertCount(1, $data['speaker_summary']);
        $row = $data['speaker_summary'][0];
        $this->assertSame('Dr. Guest', $row['speaker']);
        $this->assertSame(1, $row['responses']);
        $this->assertEquals(3.0, $row['topic_avg']);   // all "excellent"
        $this->assertEquals(4.0, $row['speaker_avg']); // all "agree"
        $this->assertCount(1, $data['speaker_raw']);

        $titles = array_map(fn ($sheet) => $sheet->title(), (new MonitorEvaluationExport($data))->sheets());
        $this->assertContains('Speaker Summary', $titles);
        $this->assertContains('Raw Feedback - Speakers', $titles);
    }

    public function test_bulk_export_lists_speakers_without_responses_and_skips_plain_activities(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        [$withSpeaker] = $this->activityWithSpeaker($owner);
        $plain = $this->makeActivity($owner, ['title' => 'Plain']);

        $data = app(ActivityEvaluationExportService::class)->bulkData(collect([$withSpeaker->fresh(), $plain->fresh()]));

        $this->assertCount(1, $data['speaker_summary']);
        $this->assertSame(0, $data['speaker_summary'][0]['responses']);
        $this->assertNull($data['speaker_summary'][0]['topic_avg']);
        $this->assertTrue($data['speaker_raw']->isEmpty());
    }

    public function test_bulk_export_for_plain_activities_has_no_speaker_sheets(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $plain = $this->makeActivity($owner);

        $data = app(ActivityEvaluationExportService::class)->bulkData(collect([$plain->fresh()]));
        $titles = array_map(fn ($sheet) => $sheet->title(), (new MonitorEvaluationExport($data))->sheets());

        $this->assertNotContains('Speaker Summary', $titles);
        $this->assertNotContains('Raw Feedback - Speakers', $titles);
    }

    public function test_monitor_export_route_downloads_for_monitor_permission(): void
    {
        $monitor = $this->userWithPermission('activities.monitor');
        $owner = $this->userWithPermission('activities.manage');
        $this->activityWithSpeaker($owner);

        $this->actingAs($monitor)
            ->get(route('ams.monitor.export'))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function activityPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Robotics Day',
            'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-10',
            'meal_plans' => [],
            'banner' => null,
            'special_order' => null,
            'activity_report' => null,
            'official_documentation' => null,
        ], $overrides);
    }

    private function makeActivity(User $owner, array $overrides = []): Activity
    {
        return Activity::create(array_merge([
            'user_id' => $owner->id,
            'title' => 'Robotics Day',
            'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-10',
        ], $overrides));
    }

    /** @return array{0: Activity, 1: ActivitySpeaker} */
    private function activityWithSpeaker(User $owner): array
    {
        $activity = $this->makeActivity($owner, ['has_speakers' => true]);
        $speaker = $activity->speakers()->create(['name' => 'Dr. Guest', 'designation' => 'Professor', 'topic' => 'Robotics', 'sort_order' => 0]);

        return [$activity, $speaker];
    }

    private function participantHash(Activity $activity): string
    {
        $attendee = User::factory()->create();
        ActivityParticipant::create([
            'activity_id' => $activity->id,
            'participant_id' => $attendee->id,
            'participant_type' => 'employee',
            'attended' => 'yes',
            'hours_attended' => 8,
        ]);

        return \App\Support\EvaluationLink::token($activity->id, 'employee', $attendee->id);
    }

    private function submitSpeakerEvaluationRow(Activity $activity, ActivitySpeaker $speaker): void
    {
        $row = $this->speakerAnswers($speaker);
        unset($row['speaker_id']);

        ActivitySpeakerEvaluation::create(array_merge($row, [
            'activity_id' => $activity->id,
            'speaker_id' => $speaker->id,
            'participant_type' => 'walkin',
            'participant_id' => null,
        ]));
    }

    private function surveyPayload(array $overrides = []): array
    {
        $payload = ['evaluator_name' => 'Tester', 'sex' => 'male', 'suggestions' => 'None', 'other_comments' => 'None'];
        foreach (['obj_1', 'obj_2', 'obj_3', 'obj_4', 'mgmt_1', 'mgmt_2', 'mgmt_3', 'mgmt_4', 'mgmt_5', 'mgmt_6', 'phys_1', 'phys_2', 'phys_3'] as $field) {
            $payload[$field] = 'agree';
        }

        return array_merge($payload, $overrides);
    }

    private function speakerAnswers(ActivitySpeaker $speaker): array
    {
        $row = ['speaker_id' => $speaker->id];
        foreach (['topic_depth_of_content', 'topic_scope_coverage', 'topic_relevance_appropriateness'] as $field) {
            $row[$field] = 'excellent';
        }
        foreach ([
            'attainment_of_objectives', 'mastery_1_command_of_subject', 'mastery_2_pace_timing',
            'mastery_3_theory_application_balance', 'mastery_4_current_trends', 'presentation_1_listened',
            'presentation_2_answered_questions', 'presentation_3_inspired_participation',
            'presentation_4_held_interest', 'acceptability_as_speaker',
        ] as $field) {
            $row[$field] = 'agree';
        }

        return $row;
    }

    private function userWithPermission(string $permissionName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'Activities', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'AMS Speaker Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}
