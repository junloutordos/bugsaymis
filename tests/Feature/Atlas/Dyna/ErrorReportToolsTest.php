<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Tools\GetErrorReportsTool;
use App\Services\Atlas\Dyna\Tools\UpdateErrorReportTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ErrorReportToolsTest extends TestCase
{
    use RefreshDatabase;

    private function person(bool $mis = false): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => $mis ? 'MIS' : 'Staff']);
        if ($mis) {
            $perm = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'T', 'description' => 'x']);
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->fresh();
    }

    private function report(User $owner, array $over = []): ErrorReport
    {
        static $n = 0;
        $n++;

        return ErrorReport::create($over + [
            'report_no' => sprintf('ERR-2026-%04d', 800 + $n), 'user_id' => $owner->id, 'title' => "Problem {$n}",
            'description' => 'Something broke on the page.', 'status' => 'open', 'priority' => 'medium', 'kind' => 'bug',
        ]);
    }

    public function test_mine_shows_only_my_reports_and_the_queue_is_for_the_mis_team(): void
    {
        $me = $this->person();
        $mis = $this->person(true);
        $mine = $this->report($me);
        $theirs = $this->report($mis);

        $own = app(GetErrorReportsTool::class)->execute($me, []);
        $this->assertSame(1, $own['total']);
        $this->assertStringContainsString($mine->report_no, json_encode($own));
        $this->assertStringNotContainsString($theirs->report_no, json_encode($own));

        $this->assertSame(['error' => 'The error report queue is only for the MIS team.'], app(GetErrorReportsTool::class)->execute($me, ['scope' => 'queue']));
        $this->assertSame(2, app(GetErrorReportsTool::class)->execute($mis, ['scope' => 'queue'])['total']);
    }

    public function test_one_report_by_number_is_visible_to_the_owner_and_mis_only(): void
    {
        $me = $this->person();
        $stranger = $this->person();
        $r = $this->report($me);

        $this->assertSame($r->report_no, app(GetErrorReportsTool::class)->execute($me, ['report_no' => $r->report_no])['report']['report_no']);
        $this->assertArrayHasKey('error', app(GetErrorReportsTool::class)->execute($stranger, ['report_no' => $r->report_no]));
    }

    public function test_the_mis_team_can_update_status_priority_and_note_after_confirming(): void
    {
        Notification::fake();
        $owner = $this->person();
        $mis = $this->person(true);
        $r = $this->report($owner);
        $tool = app(UpdateErrorReportTool::class);

        $out = $tool->execute($mis, ['report_no' => $r->report_no, 'status' => 'in_progress', 'priority' => 'high', 'action_taken' => 'Looking into it.']);
        $this->assertTrue($out['needs_confirmation']);
        $this->assertSame('open', $r->fresh()->status);

        app(DynaActionService::class)->confirm($mis, $out['pending_action_id'], 'tap');

        $fresh = $r->fresh();
        $this->assertSame('in_progress', $fresh->status);
        $this->assertSame('high', $fresh->priority);
        $this->assertSame('Looking into it.', $fresh->action_taken);
    }

    public function test_others_cannot_update_and_bad_values_are_refused_before_asking(): void
    {
        $owner = $this->person();
        $mis = $this->person(true);
        $r = $this->report($owner);
        $tool = app(UpdateErrorReportTool::class);

        $this->assertArrayHasKey('error', $tool->execute($owner, ['report_no' => $r->report_no, 'status' => 'resolved']));
        $this->assertArrayHasKey('error', $tool->execute($mis, ['report_no' => $r->report_no, 'status' => 'bogus']));
        $this->assertArrayHasKey('error', $tool->execute($mis, ['report_no' => $r->report_no]));
        $this->assertSame('open', $r->fresh()->status);
    }
}
