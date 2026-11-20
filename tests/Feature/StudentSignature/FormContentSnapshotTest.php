<?php

namespace Tests\Feature\StudentSignature;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpReport;
use App\Services\ALP\AlpComplianceService;
use App\Services\StudentSignature\FormContentSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\TestCase;

class FormContentSnapshotTest extends TestCase
{
    use MakesAlpFixtures, RefreshDatabase;

    private FormContentSnapshot $snap;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        $this->snap = app(FormContentSnapshot::class);
    }

    private function doc($cycle, string $type): AlpDocument
    {
        app(AlpComplianceService::class)->seedDocuments($cycle);

        return AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', $type)->firstOrFail();
    }

    private function activity($cycle, string $title, string $start = '2026-09-10'): AlpActivity
    {
        return AlpActivity::create([
            'alp_program_cycle_id' => $cycle->id, 'title' => $title, 'activity_type' => 'regular',
            'start_date' => $start, 'end_date' => $start, 'venue' => 'Gymnasium', 'learning_outcomes' => 'Learn',
            'target_participants' => 'All members', 'budget_amount' => 500, 'status' => 'draft',
        ]);
    }

    public function test_a_letter_snapshot_is_stable_and_ignores_key_order(): void
    {
        $doc = $this->doc($this->alpCycle(), 'application');
        $doc->content = ['b' => 'two', 'a' => ['y' => 1, 'x' => 2]];
        $one = $this->snap->hash($doc);
        $doc->content = ['a' => ['x' => 2, 'y' => 1], 'b' => 'two'];

        $this->assertSame($one, $this->snap->hash($doc));
        $this->assertSame(64, strlen($one));
    }

    public function test_a_letter_snapshot_changes_when_a_section_changes_but_not_on_touch_or_status(): void
    {
        $doc = $this->doc($this->alpCycle(), 'constitution');
        $doc->content = ['a2_active_members' => 'Original'];
        $doc->save();
        $before = $this->snap->hash($doc->fresh());

        AlpDocument::whereKey($doc->id)->update(['status' => 'submitted', 'updated_at' => now()->addDay()]);
        $this->assertSame($before, $this->snap->hash($doc->fresh()));

        $doc->content = ['a2_active_members' => 'Changed'];
        $doc->save();
        $this->assertNotSame($before, $this->snap->hash($doc->fresh()));
    }

    public function test_the_calendar_snapshot_follows_the_activities_it_lists(): void
    {
        $cycle = $this->alpCycle();
        $other = $this->alpCycle('Other Club');
        $activity = $this->activity($cycle, 'Reading Camp');
        $doc = $this->doc($cycle, 'calendar');
        $before = $this->snap->hash($doc);

        $this->activity($other, 'Unrelated');                  // another cycle: no effect
        $activity->touch();                                      // updated_at only: no effect
        $this->assertSame($before, $this->snap->hash($doc->fresh()));

        $activity->update(['start_date' => '2026-09-17', 'end_date' => '2026-09-17']);
        $this->assertNotSame($before, $this->snap->hash($doc->fresh()));
    }

    public function test_the_calendar_snapshot_changes_when_an_activity_is_added(): void
    {
        $cycle = $this->alpCycle();
        $doc = $this->doc($cycle, 'calendar');
        $before = $this->snap->hash($doc);

        $this->activity($cycle, 'New one');

        $this->assertNotSame($before, $this->snap->hash($doc->fresh()));
    }

    public function test_the_financial_report_snapshot_follows_its_figures_not_its_workflow(): void
    {
        $cycle = $this->alpCycle();
        $report = AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'financial', 'period' => 'Q1',
            'form_code' => 'PSHS-00-F-DSA-34', 'version_no' => 2, 'revision_no' => 0,
            'data' => ['opening_balance' => 100, 'total_income' => 500, 'income' => ['membership_fees' => ['amount' => 500]]],
            'status' => 'draft',
        ]);
        $before = $this->snap->hash($report);

        AlpReport::whereKey($report->id)->update(['status' => 'submitted', 'submitted_at' => now()]);
        $this->assertSame($before, $this->snap->hash($report->fresh()));

        $report->data = ['opening_balance' => 100, 'total_income' => 650, 'income' => ['membership_fees' => ['amount' => 650]]];
        $report->save();
        $this->assertNotSame($before, $this->snap->hash($report->fresh()));
    }

    public function test_two_different_forms_never_share_a_hash(): void
    {
        $cycle = $this->alpCycle();
        app(AlpComplianceService::class)->seedDocuments($cycle);

        $hashes = AlpDocument::where('alp_program_cycle_id', $cycle->id)->get()->map(fn ($d) => $this->snap->hash($d))->all();

        $this->assertSame(count($hashes), count(array_unique($hashes)));
    }
}
