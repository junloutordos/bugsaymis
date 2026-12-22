<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Mail\IpcrV2RowsToRateMail;
use App\Mail\IpcrV2StatusMail;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RatingSendBackTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private User $admin;
    private User $rater;
    private IpcrV2Record $record;
    private $rated;
    private $waiting;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app(IpcrV2PermissionSeeder::class)->run();
        $this->admin = $this->withRole($this->person('Root', ['email' => 'root@crc.pshs.edu.ph']), 'Administrator');
        \App\Models\Role::where('name', 'Administrator')->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));
        $this->rater = $this->person('Rater');
        $this->record = $this->record($this->person('Ratee'));
        $this->rated = $this->support($this->record, ['rater_id' => $this->rater->id, 'rated_by_id' => $this->rater->id, 'rated_at' => now(), 'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4]);
        $this->waiting = $this->support($this->record, ['rater_id' => $this->rater->id]);
    }

    private function sendBack(User $actor, string $reason = 'Please attach the proof')
    {
        return $this->actingAs($actor->fresh())->post(route('ipcr-v2.rating.send-back', $this->record->id), ['reason' => $reason]);
    }

    public function test_it_goes_back_with_scores_and_raters_kept_and_the_employee_told_why(): void
    {
        $this->sendBack($this->admin)->assertSessionHasNoErrors();

        $this->assertSame('Targets Approved', $this->record->fresh()->status);
        $this->assertSame('4.00', $this->rated->fresh()->row_average);
        $this->assertSame($this->rater->id, $this->waiting->fresh()->rater_id);
        $this->assertSame('Please attach the proof', $this->record->statusLogs()->where('action_type', 'sent_back')->firstOrFail()->remarks);
        Mail::assertQueued(IpcrV2StatusMail::class, fn ($m) => $m->recipient->id === $this->record->user_id && $m->remarks === 'Please attach the proof');
    }

    public function test_only_a_changed_row_loses_its_score_and_resubmitting_tells_raters_with_open_rows(): void
    {
        $other = $this->support($this->record, ['rater_id' => $this->rater->id, 'rated_at' => now(), 'quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5]);
        $this->sendBack($this->admin);
        $this->rated->fresh()->update(['actual_accomplishment' => 'now with proof']);

        app(IpcrV2WorkflowService::class)->transition($this->record->fresh(), IpcrV2WorkflowService::STATUS_FOR_RATING);

        $this->assertNull($this->rated->fresh()->row_average);
        $this->assertSame('5.00', $other->fresh()->row_average);
        $this->assertSame($this->rater->id, $this->rated->fresh()->rater_id);
        $this->assertStringContainsString('2 rows', Mail::queued(IpcrV2RowsToRateMail::class)->last()->headline);
    }

    public function test_others_a_missing_reason_and_a_closed_period_are_refused(): void
    {
        $this->sendBack($this->rater)->assertForbidden();
        $this->sendBack($this->admin, '')->assertSessionHasErrors('reason');
        $this->record->period->update(['status' => 'closed']);
        $this->sendBack($this->admin)->assertForbidden();
        $this->assertSame('Submitted for Rating', $this->record->fresh()->status);
    }

    public function test_sending_back_from_my_unit_does_not_land_on_a_closed_page(): void
    {
        $this->actingAs($this->admin->fresh())->from(route('my-unit-ipcr-v2.show', $this->record->id))
            ->post(route('ipcr-v2.rating.send-back', $this->record->id), ['reason' => 'x'])
            ->assertRedirect(route('my-unit-ipcr-v2.index'));
    }

    public function test_the_notice_says_it_was_sent_back_rather_than_approved(): void
    {
        $this->sendBack($this->admin);

        $mail = Mail::queued(IpcrV2StatusMail::class)->first();
        $this->assertSame('Sent back to you to fix and resubmit for rating', $mail->newStatus);
        $html = $mail->render();
        $this->assertStringContainsString('Reason', $html);
        $this->assertStringNotContainsString('Targets Approved', $html);
    }
}
