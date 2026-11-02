<?php

namespace Tests\Feature;

use App\Models\ErrorOccurrence;
use App\Models\ErrorReport;
use App\Models\ErrorReportEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ErrorReportSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_columns_and_tables_exist_and_old_rows_default_to_bug(): void
    {
        $this->assertTrue(Schema::hasColumns('error_reports', [
            'kind', 'evidence_level', 'classification', 'fingerprint', 'occurrence_id', 'duplicate_of_id',
            'affected_count', 'triage', 'triage_status', 'triage_error', 'triaged_at', 'plan_md', 'activity', 'resolution',
        ]));
        $this->assertTrue(Schema::hasTable('error_occurrences'));
        $this->assertTrue(Schema::hasTable('error_report_subscribers'));
        $this->assertTrue(Schema::hasTable('error_report_events'));

        $user = User::factory()->create();
        $report = ErrorReport::create([
            'report_no' => 'ERR-2026-0001', 'user_id' => $user->id, 'title' => 't',
            'description' => 'Clicking save does nothing at all', 'status' => 'open', 'priority' => 'medium',
        ])->fresh();

        $this->assertSame('bug', $report->kind);
        $this->assertSame(1, $report->affected_count);

        $occ = ErrorOccurrence::create([
            'reference' => 'ERR-261102-ABCDE', 'request_id' => 'r1', 'user_id' => $user->id, 'status' => 500,
            'exception_class' => \RuntimeException::class, 'message' => 'boom',
            'frames' => [['file' => 'app/X.php', 'line' => 3, 'function' => 'f']],
            'route_name' => 'x.y', 'url_path' => 'x/y', 'fingerprint' => sha1('a'), 'created_at' => now(),
        ])->fresh();
        $this->assertSame('app/X.php', $occ->frames[0]['file']);

        $event = ErrorReportEvent::create(['error_report_id' => $report->id, 'type' => 'received', 'created_at' => now()]);
        $this->assertSame(1, $report->events()->count());
        $this->assertSame($event->id, $report->events()->first()->id);

        $report->subscribers()->syncWithoutDetaching([$user->id]);
        $report->subscribers()->syncWithoutDetaching([$user->id]);
        $this->assertSame(1, $report->subscribers()->count());
    }
}
