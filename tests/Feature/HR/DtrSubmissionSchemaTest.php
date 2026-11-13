<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrSubmission;
use App\Models\HR\DtrSubmissionSetting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DtrSubmissionSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_exist_and_defaults_seeded(): void
    {
        foreach (['dtr_submissions', 'dtr_submission_settings', 'dtr_submission_reminders'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }

        foreach (['plantilla', 'non_plantilla'] as $group) {
            $s = DtrSubmissionSetting::forGroup($group);
            $this->assertSame('2026-11-01', $s->required_from->format('Y-m-d'));
            $this->assertSame(5, (int) $s->due_days_after_period_end);
            $this->assertSame(15, (int) $s->expected_cycle_days);
            $this->assertSame(7, (int) $s->auto_lock_working_days);
        }
    }

    public function test_unique_period_per_user(): void
    {
        $u = User::factory()->create();
        $row = ['user_id' => $u->id, 'group' => 'plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30'];
        DtrSubmission::create($row);

        $this->expectException(QueryException::class);
        DtrSubmission::create($row);
    }
}
