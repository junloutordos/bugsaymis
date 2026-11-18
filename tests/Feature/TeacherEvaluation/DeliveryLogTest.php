<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Delivery;
use App\Services\TeacherEvaluation\DeliveryLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class DeliveryLogTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    public function test_record_creates_a_row(): void
    {
        $period = $this->period();
        $user = $this->employee();

        $row = app(DeliveryLog::class)->record($period->id, $user->id, 'teacher', 1, 'sent');

        $this->assertSame(1, Delivery::count());
        $this->assertSame('teacher', $row->kind);
        $this->assertSame('sent', $row->email_status);
    }

    public function test_record_twice_for_the_same_key_updates_instead_of_duplicating(): void
    {
        $period = $this->period();
        $user = $this->employee();
        $log = app(DeliveryLog::class);

        $log->record($period->id, $user->id, 'unit_head', 2, 'failed', 'SMTP down');
        $log->record($period->id, $user->id, 'unit_head', 2, 'sent');

        $this->assertSame(1, Delivery::count());
        $row = Delivery::first();
        $this->assertSame('sent', $row->email_status);
        $this->assertNotNull($row->sent_at);
        $this->assertNull($row->error);
    }

    public function test_sent_at_is_null_unless_sent(): void
    {
        $period = $this->period();
        $user = $this->employee();

        $row = app(DeliveryLog::class)->record($period->id, $user->id, 'teacher', 1, 'failed', str_repeat('x', 900));

        $this->assertNull($row->sent_at);
        $this->assertSame(500, strlen($row->error));
    }
}
