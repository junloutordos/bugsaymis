<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\Accomplishment;
use App\Models\AccomplishmentPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The diary entries behind a row are what the rater saw: changing them sends the row back to be rated. */
class EvidenceLockTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private function returnedRatedRow()
    {
        $this->enableRowRaters();
        $record = $this->record($this->person('A'), 'Targets Approved');
        $rater = $this->person('R');
        $item = $this->support($record, ['rater_id' => $rater->id]);
        $entry = Accomplishment::create(['user_id' => $record->user_id, 'ipcr_v2_support_item_id' => $item->id, 'accomplishment_date' => '2026-03-01', 'description' => 'seen']);
        $item->update(['quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5, 'rated_by_id' => $rater->id, 'rated_at' => now()]);

        return [$record, $item, $entry];
    }

    public function test_editing_linked_evidence_means_the_row_is_rated_again(): void
    {
        [, $item, $entry] = $this->returnedRatedRow();

        $entry->update(['description' => 'different']);

        $this->assertNull($item->fresh()->rated_at);
        $this->assertNull($item->fresh()->row_average);
    }

    public function test_adding_a_proof_or_removing_an_entry_does_too(): void
    {
        [, $item, $entry] = $this->returnedRatedRow();
        AccomplishmentPhoto::create(['accomplishment_id' => $entry->id, 'file_name' => 'new.pdf', 'google_drive_link' => 'https://example.org/x']);
        $this->assertNull($item->fresh()->rated_at);

        $item->fresh()->update(['rated_at' => now(), 'row_average' => 5]);
        $entry->delete();
        $this->assertNull($item->fresh()->rated_at);
    }

    public function test_ratings_already_submitted_are_never_wiped(): void
    {
        [$record, $item, $entry] = $this->returnedRatedRow();
        $record->update(['status' => 'Submitted to PMT']);

        $entry->delete();

        $this->assertNotNull($item->fresh()->rated_at);
    }

    public function test_a_committee_update_is_imported_unlinked_once_entries_are_locked(): void
    {
        $this->enableRowRaters();
        $user = $this->person('A');
        $committee = $this->committee('Sports');
        $seat = $this->seat($user, $committee, 'member');
        $seat->academicTerm->update(['is_current' => true]);
        $function = \App\Models\EmployeeFunction::create([
            'user_id' => $user->id, 'academic_term_id' => $seat->academic_term_id, 'function_type' => 'support', 'source_type' => 'load_assignment',
            'sync_source_key' => "committee_assignment:{$seat->id}", 'label' => 'Sports', 'weight_mode' => 'auto', 'created_by' => $user->id,
        ]);
        $this->support($this->record($user), ['employee_function_id' => $function->id]);
        $task = \App\Models\CommitteeTask::create(['committee_id' => $committee->id, 'title' => 'T', 'created_by' => $user->id]);
        $update = \App\Models\CommitteeTaskUpdate::create(['committee_task_id' => $task->id, 'user_id' => $user->id, 'body' => 'late', 'is_accomplishment' => true]);

        $entry = app(\App\Services\PerformanceManagement\CommitteeAccomplishmentDiary::class)->import($user, $update);

        $this->assertNull($entry->ipcr_v2_support_item_id);
    }
}
