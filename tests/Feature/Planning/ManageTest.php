<?php

namespace Tests\Feature\Planning;

use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarActivityLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ManageTest extends TestCase
{
    use RefreshDatabase;

    private function officer(): User
    {
        (new PlanningPermissionSeeder)->run();
        $u = User::factory()->create(['status' => 'active']);
        $u->roles()->attach(Role::where('name', 'Planning Officer')->firstOrFail()->id);

        return $u;
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'title' => 'Foundation Day', 'kind' => 'activity', 'dates' => ['2027-02-08', '2027-02-09'],
            'budget' => 25000.50,
        ], $over);
    }

    private function csv(string $body): array
    {
        return ['file_base64' => 'data:text/csv;base64,'.base64_encode($body), 'filename' => 'calendar.csv'];
    }

    public function test_plain_users_cannot_manage_the_calendar(): void
    {
        $u = User::factory()->create(['status' => 'active']);

        $this->actingAs($u)->get(route('planning.calendar.manage'))->assertForbidden();
        $this->actingAs($u)->postJson(route('planning.calendar.activities.store'), $this->payload())->assertForbidden();
        $this->actingAs($u)->postJson(route('planning.calendar.import'), $this->csv("title\nX"))->assertForbidden();
    }

    public function test_manage_needs_the_budget_permission_too_so_budgets_cannot_leak(): void
    {
        (new PlanningPermissionSeeder)->run();
        $role = Role::create(['name' => 'Manage Only']);
        $role->permissions()->attach(\App\Models\Permission::where('name', 'planning.calendar.manage')->value('id'));
        $u = User::factory()->create(['status' => 'active']);
        $u->roles()->attach($role->id);

        $this->actingAs($u)->get(route('planning.calendar.manage'))->assertForbidden();
    }

    public function test_manage_page_lists_entries_with_budget_for_the_officer(): void
    {
        $o = $this->officer();
        $this->actingAs($o)->post(route('planning.calendar.activities.store'), $this->payload());

        $this->actingAs($o)->get(route('planning.calendar.manage'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Planning/Calendar/Manage')
                ->has('activities', 1)
                ->where('activities.0.title', 'Foundation Day')
                ->where('activities.0.budget', 25000.5));
    }

    public function test_create_stores_dates_budget_and_writes_an_audit_row(): void
    {
        $o = $this->officer();
        $proponent = User::factory()->create(['status' => 'active']);

        $this->actingAs($o)->post(route('planning.calendar.activities.store'), $this->payload(['proponent_id' => $proponent->id]))
            ->assertRedirect();

        $a = CalendarActivity::firstOrFail();
        $this->assertSame('programmed', $a->status);
        $this->assertEquals(25000.50, $a->budget);
        $this->assertEquals(25000.50, $a->budget_remaining);
        $this->assertSame($proponent->id, $a->proponent_id);
        $this->assertSame(['2027-02-08', '2027-02-09'], $a->dates->pluck('date')->map->format('Y-m-d')->all());
        $log = CalendarActivityLog::firstOrFail();
        $this->assertSame('created', $log->action);
        $this->assertSame($o->id, $log->actor_id);
    }

    public function test_create_validates_input(): void
    {
        $this->actingAs($this->officer())->postJson(route('planning.calendar.activities.store'), ['title' => '', 'dates' => [], 'budget' => -5, 'kind' => 'party'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'dates', 'budget', 'kind']);
    }

    public function test_update_logs_before_and_after_and_shifts_remaining_budget(): void
    {
        $o = $this->officer();
        $this->actingAs($o)->post(route('planning.calendar.activities.store'), $this->payload(['budget' => 10000]));
        $a = CalendarActivity::firstOrFail();

        $this->actingAs($o)->put(route('planning.calendar.activities.update', $a), $this->payload(['title' => 'Foundation Week', 'budget' => 12000, 'dates' => ['2027-02-10']]))
            ->assertRedirect();

        $a->refresh();
        $this->assertSame('Foundation Week', $a->title);
        $this->assertEquals(12000, $a->budget);
        $this->assertEquals(12000, $a->budget_remaining);
        $this->assertSame(['2027-02-10'], $a->dates->pluck('date')->map->format('Y-m-d')->all());
        $log = CalendarActivityLog::where('action', 'updated')->firstOrFail();
        $this->assertSame('Foundation Day', $log->before['title']);
        $this->assertSame('Foundation Week', $log->after['title']);
    }

    public function test_cancel_marks_cancelled_zeroes_remaining_and_records_the_reason(): void
    {
        $o = $this->officer();
        $this->actingAs($o)->post(route('planning.calendar.activities.store'), $this->payload());
        $a = CalendarActivity::firstOrFail();

        $this->actingAs($o)->postJson(route('planning.calendar.activities.cancel', $a), ['reason' => 'Moved to next school year'])->assertOk();

        $this->assertSame('cancelled', $a->fresh()->status);
        $this->assertEquals(0, $a->fresh()->budget_remaining);
        $this->assertSame('Moved to next school year', CalendarActivityLog::where('action', 'cancelled')->firstOrFail()->reason);
        $this->actingAs($o)->putJson(route('planning.calendar.activities.update', $a), $this->payload())->assertUnprocessable();
    }

    public function test_import_preview_flags_bad_rows_and_saves_nothing(): void
    {
        $o = $this->officer();
        User::factory()->create(['status' => 'active', 'email' => 'maria@crc.pshs.edu.ph']);
        $this->actingAs($o)->post(route('planning.calendar.activities.store'), $this->payload(['title' => 'Existing']));

        $csv = "title,kind,start,end,budget,proponent_email\n"
            ."Science Fair,activity,2027-03-01,2027-03-03,\"₱15,000.00\",maria@crc.pshs.edu.ph\n"
            ."Quiz Bee,competition,2027-03-10,,5000,\n"
            .",activity,2027-03-11,,100,\n"
            ."Bad Date,activity,not-a-date,,100,\n"
            ."Ghost Owner,activity,2027-03-12,,100,nobody@crc.pshs.edu.ph\n"
            ."Existing,activity,2027-03-13,,100,\n";

        $res = $this->actingAs($o)->postJson(route('planning.calendar.import'), $this->csv($csv))->assertOk()->json();

        $this->assertSame(2, $res['valid']);
        $this->assertSame(4, $res['invalid']);
        $this->assertSame(['2027-03-01', '2027-03-02', '2027-03-03'], $res['rows'][0]['dates']);
        $this->assertEquals(15000, $res['rows'][0]['budget']);
        $this->assertSame('competition', $res['rows'][1]['kind']);
        $this->assertNotEmpty($res['rows'][2]['errors']);
        $this->assertNotEmpty($res['rows'][5]['errors']);
        $this->assertSame(1, CalendarActivity::count());
    }

    public function test_import_commit_is_all_or_nothing(): void
    {
        $o = $this->officer();

        $bad = "title,start,budget\nGood,2027-03-01,100\n,2027-03-02,100\n";
        $this->actingAs($o)->postJson(route('planning.calendar.import'), $this->csv($bad) + ['commit' => true])->assertUnprocessable();
        $this->assertSame(0, CalendarActivity::count());

        $good = "title,start,end,budget\nGood,2027-03-01,2027-03-02,100\nAlso Good,2027-03-05,,200\n";
        $this->actingAs($o)->postJson(route('planning.calendar.import'), $this->csv($good) + ['commit' => true])->assertOk()->assertJson(['created' => 2]);
        $this->assertSame(2, CalendarActivity::count());
        $this->assertSame(2, CalendarActivityLog::where('action', 'imported')->count());
        $this->assertSame(2, CalendarActivity::where('title', 'Good')->firstOrFail()->dates()->count());
    }

    public function test_import_reads_xlsx_with_excel_date_cells(): void
    {
        $sheet = new Spreadsheet;
        $ws = $sheet->getActiveSheet();
        $ws->fromArray([['Title', 'Start', 'Budget'], ['Excel Fair', Date::PHPToExcel(new \DateTime('2027-04-05')), 7500]]);
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        (new Xlsx($sheet))->save($tmp);
        $b64 = base64_encode(file_get_contents($tmp));
        @unlink($tmp);

        $res = $this->actingAs($this->officer())->postJson(route('planning.calendar.import'), ['file_base64' => $b64, 'filename' => 'cal.xlsx'])->assertOk()->json();

        $this->assertSame(1, $res['valid']);
        $this->assertSame(['2027-04-05'], $res['rows'][0]['dates']);
    }
}
