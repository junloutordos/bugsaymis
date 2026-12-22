<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\AuditLog;
use App\Models\Division;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2PdfService;
use App\Services\IPCRV2\IpcrV2SummaryService;
use App\Services\IPCRV2\Rating\RowRaterView;
use App\Services\IPCRV2\Rating\RowRatingSettings;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RowRaterViewTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private User $chief;
    private User $rater;
    private IpcrV2Record $record;

    protected function setUp(): void
    {
        parent::setUp();
        app(IpcrV2PermissionSeeder::class)->run();
        $division = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->chief = $this->withRole($this->person('Chief', ['email' => 'chief@crc.pshs.edu.ph']), 'DivisionChief');
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::whereIn('name', ['ipcr.v2.view', 'ipcr.v2.approve'])->pluck('id'));
        $division->update(['division_chief_id' => $this->chief->id]);
        $this->chief->update(['division_id' => $division->id]);
        $this->rater = $this->person('Rater');
        $this->record = $this->record($this->person('Ratee', ['division_id' => $division->id]));
        $this->support($this->record, ['rater_id' => $this->rater->id, 'rater_reason' => 'ALP Coordinator', 'na_columns' => ['efficiency'], 'quality_rating' => 5, 'timeliness_rating' => 4, 'row_average' => 4.5]);
        $this->support($this->record, ['na_requested_by' => $this->rater->id, 'rater_id' => $this->rater->id, 'na_reason' => 'none due']);
    }

    public function test_the_record_page_says_who_rates_each_row(): void
    {
        $this->actingAs($this->chief->fresh())->get(route('division-chief-ipcr-v2.show', $this->record->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rowRaters', 2)
            ->where('rowRaters.0.rater', 'Rater')
            ->where('rowRaters.0.reason', 'ALP Coordinator')
            ->where('rowRaters.0.state', 'rated')
            ->where('rowRaters.0.can_confirm', false)
            ->where('rowRaters.1.state', 'na_pending')
            ->where('rowRaters.1.can_confirm', true)
            ->where('ipcr.support_items.0.off_columns', ['efficiency']));
    }

    public function test_an_older_record_shows_nothing_new(): void
    {
        $this->record->update(['rating_rules_version' => 1]);

        $this->assertNull(app(RowRaterView::class)->for($this->record->fresh(), $this->chief));
    }

    public function test_the_summary_and_the_pdf_say_not_applicable(): void
    {
        $record = $this->record->fresh();
        $record->supportItems()->whereNotNull('na_requested_by')->delete();
        app(RowRaterView::class)->mark($record);

        $this->assertSame('N/A', app(IpcrV2SummaryService::class)->buildRows($record)['support'][0]['efficiency']);
        $this->assertStringContainsString('<td class="center">N/A</td>', app(IpcrV2PdfService::class)->renderHtml($record->fresh()));
    }

    public function test_only_chain_managers_change_the_settings(): void
    {
        $data = ['enabled' => true, 'require_all_rows' => false, 'allow_na' => true, 'reminder_days' => 5];

        $this->actingAs($this->chief->fresh())->put(route('ipcr-v2.rating-chain.settings'), $data)->assertForbidden();
        $hr = $this->withRole($this->person('Hr', ['email' => 'hr@crc.pshs.edu.ph']), 'HR');
        $hr->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.rating-chain.manage')->pluck('id'));
        $this->actingAs($hr->fresh())->put(route('ipcr-v2.rating-chain.settings'), $data)->assertSessionHasNoErrors();

        $this->assertTrue(app(RowRatingSettings::class)->enabled());
        $this->assertFalse(app(RowRatingSettings::class)->requireAllRows());
        $this->assertSame(5, app(RowRatingSettings::class)->reminderDays());
        $this->assertTrue(AuditLog::where('action', 'like', '%setting%')->exists());
    }
}
