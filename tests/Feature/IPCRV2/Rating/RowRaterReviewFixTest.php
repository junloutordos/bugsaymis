<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Mail\IpcrV2RowsToRateMail;
use App\Models\Accomplishment;
use App\Models\AccomplishmentPhoto;
use App\Models\AuditLog;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\IPCRV2\Rating\RatingChainOverview;
use App\Services\IPCRV2\Rating\RowRatingService;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RowRaterReviewFixTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private const SCORES = ['quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->enableRowRaters();
    }

    private function submit(IpcrV2Record $record): void
    {
        app(IpcrV2WorkflowService::class)->transition($record->fresh(), IpcrV2WorkflowService::STATUS_FOR_RATING);
    }

    private function chiefOf(User $user): User
    {
        $division = \App\Models\Division::create(['division_name' => 'CID', 'status' => 'active']);
        $chief = $this->person('Chief ' . uniqid());
        $division->update(['division_chief_id' => $chief->id]);
        $user->update(['division_id' => $division->id]);

        return $chief;
    }

    private function toldTimes(User $user): int
    {
        return Mail::queued(IpcrV2RowsToRateMail::class, fn ($mail) => $mail->recipient->is($user))->count();
    }

    public function test_a_rows_rater_can_open_its_uploaded_proof_and_nobody_elses_rater_can(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('proofs/a.pdf', 'x');
        app(IpcrV2PermissionSeeder::class)->run();
        $rater = $this->withRole($this->person('Rater', ['email' => 'r@crc.pshs.edu.ph']), 'Employee');
        $other = $this->withRole($this->person('Other', ['email' => 'o@crc.pshs.edu.ph']), 'Employee');
        $record = $this->record($this->person('Ratee'));
        $item = $this->support($record, ['rater_id' => $rater->id]);
        $this->support($record, ['rater_id' => $other->id]);
        $entry = Accomplishment::create(['user_id' => $record->user_id, 'ipcr_v2_support_item_id' => $item->id, 'accomplishment_date' => '2026-03-01', 'description' => 'seen']);
        $photo = AccomplishmentPhoto::create(['accomplishment_id' => $entry->id, 'file_name' => 'a.pdf', 'local_path' => 'proofs/a.pdf']);
        $rater->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));

        $this->actingAs($rater->fresh())->get(route('my-accomplishments.photos.file', $photo->id))->assertOk();
        $this->actingAs($other->fresh())->get(route('my-accomplishments.photos.file', $photo->id))->assertForbidden();
    }

    public function test_an_ipcr_submitted_before_the_switch_keeps_the_old_method_when_resubmitted(): void
    {
        $record = $this->record($this->person('Ratee'), 'Targets Approved', 1);
        $record->update(['submitted_for_rating_at' => now()->subMonth()]);
        $item = $this->support($record, ['quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5]);

        $this->submit($record);

        $this->assertSame(1, $record->fresh()->rating_rules_version);
        $this->assertSame('5.00', $item->fresh()->row_average);
    }

    public function test_an_early_chair_score_follows_the_columns_that_apply(): void
    {
        $record = $this->record($this->person('Ratee'), 'Targets Approved', 1);
        $rater = $this->person('Chair');
        $item = $this->support($record, ['rater_id' => $rater->id, 'plan_na_columns' => ['efficiency'], 'quality_rating' => 5, 'efficiency_rating' => 1, 'timeliness_rating' => 5, 'row_average' => 3.67, 'chair_rated_by' => $rater->id, 'chair_rated_at' => now()]);
        $item->update(['rater_id' => null]);
        \App\Models\IPCRV2\IpcrV2SupportItem::whereKey($item->id)->update(['rater_id' => $rater->id]);
        $this->assertAssignmentKeeps($record, $item, $rater);
    }

    private function assertAssignmentKeeps(IpcrV2Record $record, $item, User $rater): void
    {
        // The chain picks the chair for this row; stand in for it by fixing the resolver's answer.
        $this->mock(\App\Services\IPCRV2\Rating\RaterResolver::class, fn ($mock) => $mock->shouldReceive('resolve')
            ->andReturn(new \App\Services\IPCRV2\Rating\RaterResolution($rater, 'Committee chair')));
        $this->term()->update(['is_current' => true]);
        \App\Models\IPCRV2\IpcrV2SupportItem::whereKey($item->id)->update(['rater_id' => null]);

        $this->submit($record);

        $this->assertNull($item->fresh()->efficiency_rating);
        $this->assertSame('5.00', $item->fresh()->row_average);
    }

    public function test_changing_an_entry_before_first_submission_drops_an_early_chair_score(): void
    {
        $record = $this->record($this->person('Ratee'), 'Targets Approved', 1);
        $chair = $this->person('Chair');
        $item = $this->support($record, self::SCORES + ['row_average' => 4, 'chair_rated_by' => $chair->id, 'chair_rated_at' => now()]);

        $item->update(['actual_accomplishment' => 'something else']);

        $this->assertNull($item->fresh()->row_average);
        $this->assertNull($item->fresh()->chair_rated_at);
        $this->assertTrue(AuditLog::where('action', 'ipcr.row.rating_cleared')->exists());
    }

    public function test_health_lists_submitted_rows_with_no_active_rater(): void
    {
        $record = $this->record($this->person('Ratee'));
        $gone = $this->person('Gone', ['status' => 'inactive']);
        $this->support($record, ['label' => 'No one', 'rater_id' => null]);
        $this->support($record, ['label' => 'Left', 'rater_id' => $gone->id]);
        $this->support($record, ['label' => 'Fine', 'rater_id' => $this->person('Here')->id]);

        $health = app(RatingChainOverview::class)->health($this->term());

        $this->assertSame(['Ratee: Left', 'Ratee: No one'], collect($health['stranded_rows'])->sort()->values()->all());
    }

    public function test_withdrawing_a_not_applicable_mark_on_a_scored_row_tells_the_chief(): void
    {
        $ratee = $this->person('Ratee');
        $chief = $this->chiefOf($ratee);
        $rater = $this->person('Rater');
        $record = $this->record($ratee->fresh());
        $item = $this->support($record, ['rater_id' => $rater->id] + self::SCORES + ['row_average' => 4, 'na_requested_by' => $rater->id, 'na_reason' => 'x']);

        app(RowRatingService::class)->withdrawNa($rater, $item->fresh());

        $this->assertSame(1, $this->toldTimes($chief));
    }

    public function test_a_resubmission_with_every_score_still_valid_tells_the_chief_again(): void
    {
        $ratee = $this->person('Ratee');
        $chief = $this->chiefOf($ratee);
        $rater = $this->person('Rater');
        $record = $this->record($ratee->fresh(), 'Targets Approved');
        $this->support($record, ['rater_id' => $rater->id, 'rated_by_id' => $rater->id, 'rated_at' => now()] + self::SCORES + ['row_average' => 4]);
        $record->update(['rows_resolved_notified_at' => now()->subWeek()]);

        $this->submit($record);

        $this->assertSame(1, $this->toldTimes($chief));
    }

    public function test_rows_that_resolve_without_an_action_are_picked_up_once(): void
    {
        $ratee = $this->person('Ratee');
        $chief = $this->chiefOf($ratee);
        $record = $this->record($ratee->fresh());
        $this->support($record, ['rater_id' => $this->person('Rater')->id] + self::SCORES + ['row_average' => 4]);

        app(RowRatingService::class)->noticeAllResolved();
        app(RowRatingService::class)->noticeAllResolved();

        $this->assertSame(1, $this->toldTimes($chief));
    }

    public function test_the_committee_page_offers_rate_only_to_the_rows_rater(): void
    {
        $admin = $this->withRole($this->person('Admin', ['email' => 'admin@crc.pshs.edu.ph']), 'Administrator');
        $member = $this->person('Member');
        $committee = $this->committee('Sports');
        $seat = $this->seat($member, $committee, 'member');
        $seat->academicTerm->update(['is_current' => true]);
        $function = \App\Models\EmployeeFunction::create([
            'user_id' => $member->id, 'academic_term_id' => $seat->academic_term_id, 'function_type' => 'support', 'source_type' => 'load_assignment',
            'sync_source_key' => "committee_assignment:{$seat->id}", 'label' => 'Sports', 'weight_mode' => 'auto', 'created_by' => $member->id,
        ]);
        $this->support($this->record($member), ['employee_function_id' => $function->id, 'rater_id' => $this->person('Someone else')->id]);

        $this->actingAs($admin)->get(route('pm-committees.show', $committee->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('members.0.items.0.can_rate', false));
    }
}
