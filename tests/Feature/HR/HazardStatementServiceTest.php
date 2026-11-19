<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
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

    private function dataUri(string $mime = 'image/png', int $bytes = 64): string
    {
        return "data:$mime;base64,".base64_encode(str_repeat('x', $bytes));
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

        foreach ([$this->dataUri('text/html'), $this->dataUri('image/png', 5 * 1024 * 1024 + 1), 'data:image/png;base64,@@@not-base64@@@'] as $bad) {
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
}
