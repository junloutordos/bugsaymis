<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\Committee;
use App\Models\HR\HazardExposureNote;
use App\Models\HR\HazardSetting;
use App\Services\HR\HazardReviewService;
use App\Models\HR\HazardEmployeeStatement;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\HazardStatementMessage;
use App\Models\User;
use App\Services\HR\HazardStatementService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Employee statements: publish, confirm / concern, HR resolution, window lifecycle. */
class HazardStatementServiceTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-07-01';
    private const TO   = '2026-07-31';

    private function service(): HazardStatementService
    {
        return app(HazardStatementService::class);
    }

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['status' => 'active'], $attrs));
    }

    private function employee(array $attrs = []): User
    {
        $u = $this->user(array_merge([
            'emp_category' => 'Plantilla Non-Teaching',
            'badge_id'     => (string) random_int(1000, 999999),
        ], $attrs));
        DtrRecord::create([
            'user_id' => $u->id, 'work_date' => '2026-07-01', 'attendance_status' => 'present', 'day_type' => 'regular',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8,
        ]);

        return $u;
    }

    /** @return array{0: HazardPeriodReview, 1: User, 2: User, 3: HazardEmployeeStatement} */
    private function published(): array
    {
        $hr = $this->user();
        $a  = $this->employee();
        $b  = $this->employee();
        $review = $this->service()->publish($hr, self::FROM, self::TO);

        return [$review, $hr, $a, $review->statements()->where('user_id', $a->id)->first(), $b];
    }

    /** A real 1x1 PNG (optionally padded past the size cap); other mimes just relabel junk bytes. */
    private function dataUri(string $mime = 'image/png', int $pad = 0): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        return "data:$mime;base64,".base64_encode($png.str_repeat("\0", $pad));
    }

    public function test_statement_tables_and_review_columns_exist(): void
    {
        $this->assertTrue(Schema::hasTable('hazard_employee_statements'));
        $this->assertTrue(Schema::hasTable('hazard_statement_messages'));
        $this->assertTrue(Schema::hasColumns('hazard_period_reviews', [
            'employee_review_opened_at', 'feedback_deadline', 'employee_review_closed_at',
        ]));
    }

    public function test_publish_creates_one_statement_per_roster_employee_with_snapshot_and_deadline(): void
    {
        [$review, , $a, $statement] = $this->published();

        $this->assertSame(HazardPeriodReview::EMPLOYEE_REVIEW, $review->status);
        $this->assertNotNull($review->feedback_deadline);
        $this->assertSame(2, $review->statements()->count());
        $this->assertSame(HazardEmployeeStatement::SENT, $statement->status);
        $this->assertSame($a->id, $statement->snapshot['user_id']);
        $this->assertArrayHasKey('daily', $statement->snapshot);
        $this->assertSame(self::FROM, $statement->snapshot['period_from']);
    }

    public function test_publish_twice_is_rejected_and_creates_no_duplicates(): void
    {
        [$review, $hr] = $this->published();

        $this->expectException(DomainException::class);
        try {
            $this->service()->publish($hr, self::FROM, self::TO);
        } finally {
            $this->assertSame(2, $review->statements()->count());
        }
    }

    public function test_publish_is_rejected_when_period_is_frozen(): void
    {
        $this->employee();
        HazardPeriodReview::create(['period_from' => self::FROM, 'period_to' => self::TO, 'status' => HazardPeriodReview::UNDER_REVIEW, 'snapshot' => ['sections' => []]]);

        $this->expectException(DomainException::class);
        $this->service()->publish($this->user(), self::FROM, self::TO);
    }

    public function test_confirm_sets_status_message_and_is_idempotent(): void
    {
        [, , $a, $statement] = $this->published();

        $this->service()->confirm($statement, $a);
        $this->service()->confirm($statement->fresh(), $a);

        $this->assertSame(HazardEmployeeStatement::CONFIRMED, $statement->fresh()->status);
        $this->assertNotNull($statement->fresh()->responded_at);
        $this->assertSame(1, $statement->messages()->where('kind', HazardStatementMessage::CONFIRM)->count());
    }

    public function test_confirm_by_another_user_is_refused(): void
    {
        [, , , $statement, $b] = $this->published();

        $this->expectException(DomainException::class);
        $this->service()->confirm($statement, $b);
    }

    public function test_concern_requires_days_inside_period_and_min_body(): void
    {
        [, , $a, $statement] = $this->published();

        foreach ([
            ['short', ['2026-07-01']],
            ['This is a proper reason text', []],
            ['This is a proper reason text', ['2026-08-02']],
            ['This is a proper reason text', ['not-a-date']],
        ] as [$body, $days]) {
            try {
                $this->service()->raiseConcern($statement, $a, $body, $days);
                $this->fail('Expected DomainException for '.json_encode([$body, $days]));
            } catch (DomainException) {
                // expected
            }
        }
        $this->assertSame(0, $statement->messages()->count());

        $this->service()->raiseConcern($statement, $a, 'I was in campus all day on this date.', ['2026-07-01', '2026-07-01']);
        $this->assertSame(HazardEmployeeStatement::CONCERN, $statement->fresh()->status);
        $this->assertSame(['2026-07-01'], $statement->messages()->first()->days);
    }

    public function test_concern_stores_valid_evidence_on_s3(): void
    {
        Storage::fake('s3');
        [, , $a, $statement] = $this->published();

        $this->service()->raiseConcern($statement, $a, 'Gate pass was not used that day.', ['2026-07-01'], $this->dataUri('image/png'));

        $key = $statement->messages()->first()->evidence_key;
        $this->assertNotNull($key);
        $this->assertStringStartsWith("hazard/statements/{$statement->review_id}/{$a->id}/", $key);
        Storage::disk('s3')->assertExists($key);
    }

    public function test_concern_rejects_oversize_or_non_image_evidence_without_s3_write(): void
    {
        Storage::fake('s3');
        [, , $a, $statement] = $this->published();

        foreach (['data:text/html;base64,'.base64_encode('<html><body>x</body></html>'), $this->dataUri('image/png', 5 * 1024 * 1024 + 1), 'data:image/png;base64,@@@not-base64@@@', 'data:image/png;base64,'.base64_encode('<script>alert(1)</script>')] as $bad) {
            try {
                $this->service()->raiseConcern($statement, $a, 'Gate pass was not used that day.', ['2026-07-01'], $bad);
                $this->fail('Expected DomainException');
            } catch (DomainException) {
                // expected
            }
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, $statement->messages()->count());
        $this->assertSame(HazardEmployeeStatement::SENT, $statement->fresh()->status);
    }

    public function test_confirm_after_window_closed_is_rejected(): void
    {
        [$review, , $a, $statement] = $this->published();
        $review->update(['employee_review_closed_at' => now(), 'status' => HazardPeriodReview::DRAFT]);

        $this->expectException(DomainException::class);
        $this->service()->confirm($statement->fresh(), $a);
    }

    public function test_proxy_view_does_not_mark_viewed_but_real_view_does(): void
    {
        [, , $a, $statement] = $this->published();

        $this->service()->markViewed($statement, $a, isProxy: true);
        $this->assertSame(HazardEmployeeStatement::SENT, $statement->fresh()->status);

        $this->service()->markViewed($statement, $a, isProxy: false);
        $this->assertSame(HazardEmployeeStatement::VIEWED, $statement->fresh()->status);
        $this->assertNotNull($statement->fresh()->viewed_at);
    }

    public function test_publish_notifies_each_employee_in_app(): void
    {
        [, , $a] = $this->published();

        $this->assertSame(1, $a->notifications()->count());
    }

    // ── Task 4: resolution, republish, window lifecycle, summary ─────────────

    public function test_decide_requires_concern_status_and_sets_resolved(): void
    {
        [, $hr, $a, $statement] = $this->published();

        try {
            $this->service()->decide($statement, $hr, HazardStatementMessage::ACCEPTED, 'Noted, will fix.');
            $this->fail('Expected DomainException: nothing to decide yet.');
        } catch (DomainException) {
            // expected
        }

        $this->service()->raiseConcern($statement, $a, 'I was in campus all day on this date.', ['2026-07-01']);
        $this->service()->decide($statement->fresh(), $hr, HazardStatementMessage::ACCEPTED, 'Noted, will fix.');

        $this->assertSame(HazardEmployeeStatement::RESOLVED, $statement->fresh()->status);
        $decision = $statement->messages()->where('kind', HazardStatementMessage::DECISION)->first();
        $this->assertSame(HazardStatementMessage::ACCEPTED, $decision->decision);
        $this->assertSame($hr->id, $decision->author_id);
    }

    public function test_republish_bumps_revision_resets_status_and_only_touches_listed_users(): void
    {
        [$review, $hr, $a, $statement, $b] = $this->published();
        $this->service()->confirm($statement, $a);
        HazardExposureNote::create(['user_id' => $a->id, 'period_from' => self::FROM, 'period_to' => self::TO, 'note' => 'Adjusted after review.']);

        $count = $this->service()->republish($review->fresh(), $hr, [$a->id]);

        $this->assertSame(1, $count);
        $fresh = $statement->fresh();
        $this->assertSame(2, $fresh->revision);
        $this->assertSame(HazardEmployeeStatement::SENT, $fresh->status);
        $this->assertSame('Adjusted after review.', $fresh->snapshot['note']);
        $this->assertSame(1, $review->statements()->where('user_id', $b->id)->first()->revision);
    }

    public function test_republish_rejected_when_window_closed(): void
    {
        [$review, $hr, $a] = $this->published();
        $this->service()->closeWindow($review->fresh(), $hr);

        $this->expectException(DomainException::class);
        $this->service()->republish($review->fresh(), $hr, [$a->id]);
    }

    public function test_close_window_marks_no_response_and_blocks_on_open_concerns_without_force(): void
    {
        [$review, $hr, $a, $statement, $b] = $this->published();
        $this->service()->raiseConcern($statement, $a, 'I was in campus all day on this date.', ['2026-07-01']);

        try {
            $this->service()->closeWindow($review->fresh(), $hr);
            $this->fail('Expected DomainException: open concern.');
        } catch (DomainException) {
            $this->assertTrue($this->service()->windowOpen($review->fresh()));
        }

        $counts = $this->service()->closeWindow($review->fresh(), $hr, force: true);

        $this->assertSame(1, $counts['concern']);
        $this->assertSame(1, $counts['no_response']);
        $this->assertSame(HazardEmployeeStatement::NO_RESPONSE, $review->statements()->where('user_id', $b->id)->first()->status);
        $this->assertFalse($this->service()->windowOpen($review->fresh()));
        $this->assertSame(HazardPeriodReview::DRAFT, $review->fresh()->status);
    }

    public function test_submit_to_committee_blocked_while_window_open(): void
    {
        [$review, $hr] = $this->published();
        $this->linkCommittee();

        $this->expectExceptionMessage('Close the employee review window');
        app(HazardReviewService::class)->submit($hr, self::FROM, self::TO);
    }

    public function test_submit_snapshot_contains_feedback_summary(): void
    {
        [$review, $hr, $a, $statement] = $this->published();
        $this->service()->confirm($statement, $a);
        $this->service()->closeWindow($review->fresh(), $hr);
        $this->linkCommittee();

        $submitted = app(HazardReviewService::class)->submit($hr, self::FROM, self::TO);

        $this->assertSame(HazardPeriodReview::UNDER_REVIEW, $submitted->status);
        $this->assertSame(1, $submitted->snapshot['feedback']['confirmed']);
        $this->assertSame(1, $submitted->snapshot['feedback']['no_response']);
        $this->assertSame(2, $submitted->snapshot['feedback']['total']);
    }

    public function test_deactivated_employee_is_excluded_from_summary_denominator(): void
    {
        [$review, , , , $b] = $this->published();
        $b->update(['status' => 'inactive']);

        $summary = $this->service()->summary($review->fresh());

        $this->assertSame(1, $summary['total']);
        $this->assertSame(1, $summary['sent']);
    }

    public function test_extend_and_remind_only_notify_unresponded(): void
    {
        [$review, $hr, $a, $statement, $b] = $this->published();
        $this->service()->confirm($statement, $a);

        $reminded = $this->service()->remind($review->fresh(), $hr);
        $this->assertSame(1, $reminded);
        $this->assertSame(1, $a->notifications()->count());
        $this->assertSame(2, $b->notifications()->count());

        $newDeadline = now()->addDays(10);
        $this->service()->extendWindow($review->fresh(), $hr, $newDeadline);
        $this->assertSame($newDeadline->toDateString(), $review->fresh()->feedback_deadline->toDateString());
    }

    public function test_republish_skips_an_employee_who_left_the_roster_after_publishing(): void
    {
        [$review, $hr, $a, $statement] = $this->published();
        $a->update(['status' => 'inactive']);

        $count = $this->service()->republish($review->fresh(), $hr, [$a->id]);

        $this->assertSame(0, $count);
        $this->assertSame(1, $statement->fresh()->revision);
    }

    public function test_resend_email_for_an_employee_without_an_email_address_is_refused(): void
    {
        [, , $a, $statement] = $this->published();
        $a->update(['email' => '']);

        $this->expectException(DomainException::class);
        $this->service()->resendEmail($statement->fresh());
    }

    public function test_confirm_is_allowed_again_after_hr_resolves_a_concern(): void
    {
        [, $hr, $a, $statement] = $this->published();
        $this->service()->raiseConcern($statement, $a, 'I was in campus all day on this date.', ['2026-07-01']);
        $this->service()->decide($statement->fresh(), $hr, HazardStatementMessage::ADJUSTED, 'Adjusted the remark.');

        $this->service()->confirm($statement->fresh(), $a);

        $this->assertSame(HazardEmployeeStatement::CONFIRMED, $statement->fresh()->status);
    }

    public function test_close_ignores_open_concerns_of_deactivated_employees(): void
    {
        [$review, $hr, $a, $statement] = $this->published();
        $this->service()->raiseConcern($statement, $a, 'I was in campus all day on this date.', ['2026-07-01']);
        $a->update(['status' => 'inactive']);

        $this->service()->closeWindow($review->fresh(), $hr);

        $this->assertNotNull($review->fresh()->employee_review_closed_at);
    }

    public function test_confirm_is_refused_while_a_concern_is_open(): void
    {
        [, , $a, $statement] = $this->published();
        $this->service()->raiseConcern($statement, $a, 'I was in campus all day on this date.', ['2026-07-01']);

        try {
            $this->service()->confirm($statement->fresh(), $a);
            $this->fail('Expected DomainException: confirming would withdraw the concern.');
        } catch (DomainException) {
            // expected
        }

        $this->assertSame(HazardEmployeeStatement::CONCERN, $statement->fresh()->status);
        $this->assertSame(0, $statement->messages()->where('kind', HazardStatementMessage::CONFIRM)->count());
    }

    public function test_remind_skips_deactivated_employees(): void
    {
        [$review, $hr, $a, , $b] = $this->published();
        $a->update(['status' => 'inactive']);

        $reminded = $this->service()->remind($review->fresh(), $hr);

        $this->assertSame(1, $reminded);
        $this->assertSame(1, $a->notifications()->count()); // only the original publish notice
        $this->assertSame(2, $b->notifications()->count());
    }

    public function test_reopening_the_window_returns_no_response_statements_to_sent_or_viewed(): void
    {
        [$review, $hr, $a, $statementA, $b] = $this->published();
        $this->service()->markViewed($statementA, $a, isProxy: false);
        $this->service()->closeWindow($review->fresh(), $hr);
        $this->assertSame(2, $review->statements()->where('status', HazardEmployeeStatement::NO_RESPONSE)->count());

        $this->service()->extendWindow($review->fresh(), $hr, now()->addDays(5));

        $this->assertSame(HazardEmployeeStatement::VIEWED, $statementA->fresh()->status);
        $this->assertSame(HazardEmployeeStatement::SENT, $review->statements()->where('user_id', $b->id)->first()->status);
    }

    private function linkCommittee(): void
    {
        $chair = $this->user(['name' => 'Chair Person']);
        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $chair->id]);
        HazardSetting::create(['committee_id' => $committee->id]);
    }
}
