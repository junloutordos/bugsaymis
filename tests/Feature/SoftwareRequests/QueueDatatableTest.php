<?php

namespace Tests\Feature\SoftwareRequests;

use App\Models\Role;
use App\Models\SoftwareRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QueueDatatableTest extends TestCase
{
    use RefreshDatabase;

    private ?User $owner = null;

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u;
    }

    private function make(string $no, array $over = []): SoftwareRequest
    {
        $this->owner ??= User::factory()->create(['account_type' => 'employee', 'name' => 'Rhea Requester']);

        return SoftwareRequest::create(array_merge([
            'request_no' => $no, 'user_id' => $this->owner->id, 'type' => 'enhancement', 'title' => 'Title '.$no,
            'description' => 'Desc', 'status' => 'triaged', 'triage_status' => 'done', 'urgency' => 'normal',
            'triage' => ['effort' => 'M', 'risks' => [['level' => 'low']]],
        ], $over));
    }

    public function test_filters_search_sort_and_all_tab(): void
    {
        $this->make('SWR-2026-0001', ['title' => 'Visitor logbook', 'triage' => ['effort' => 'S', 'risks' => [['level' => 'high']]]]);
        $this->make('SWR-2026-0002', ['title' => 'Grade export', 'type' => 'new_module', 'urgency' => 'high']);
        $this->make('SWR-2026-0003', ['title' => 'Old thing', 'status' => 'released']);
        $this->actingAs($this->admin());

        $q = fn (array $p) => $this->get(route('software-requests.manage.queue', $p));

        $q([])->assertInertia(fn ($p) => $p->where('requests.total', 2)->where('requests.data.0.request_no', 'SWR-2026-0002')); // same filing time: higher request no. first
        $q(['tab' => 'all'])->assertInertia(fn ($p) => $p->where('requests.total', 3)->where('counts.all', 3));
        $q(['search' => 'logbook'])->assertInertia(fn ($p) => $p->where('requests.total', 1));
        $q(['search' => 'Rhea'])->assertInertia(fn ($p) => $p->where('requests.total', 2));
        $q(['type' => 'new_module'])->assertInertia(fn ($p) => $p->where('requests.total', 1)->where('requests.data.0.request_no', 'SWR-2026-0002'));
        $q(['risk' => 'high'])->assertInertia(fn ($p) => $p->where('requests.total', 1)->where('requests.data.0.request_no', 'SWR-2026-0001'));
        $q(['effort' => 'S'])->assertInertia(fn ($p) => $p->where('requests.total', 1));
        $q(['tab' => 'all', 'status' => 'released'])->assertInertia(fn ($p) => $p->where('requests.total', 1));
        $q(['sort' => 'title', 'dir' => 'asc'])->assertInertia(fn ($p) => $p->where('requests.data.0.title', 'Grade export'));
        $q(['sort' => 'effort', 'dir' => 'desc'])->assertInertia(fn ($p) => $p->where('requests.data.0.effort', 'M'));
        $q(['search' => '%'])->assertInertia(fn ($p) => $p->where('requests.total', 0)); // wildcard is escaped
    }

    public function test_default_order_is_latest_request_first_whatever_the_urgency(): void
    {
        $old = $this->make('SWR-2026-0001', ['urgency' => 'high']);
        $mid = $this->make('SWR-2026-0002', ['urgency' => 'low']);
        $new = $this->make('SWR-2026-0003', ['urgency' => 'normal']);
        // Filing time, not request number, decides: the lowest number is the newest here.
        $old->forceFill(['created_at' => '2026-12-05 09:00:00'])->saveQuietly();
        $mid->forceFill(['created_at' => '2026-12-03 09:00:00'])->saveQuietly();
        $new->forceFill(['created_at' => '2026-12-01 09:00:00'])->saveQuietly();
        $this->actingAs($this->admin());

        $order = fn (array $p) => collect($this->get(route('software-requests.manage.queue', $p))->viewData('page')['props']['requests']['data'])->pluck('request_no')->all();

        $this->assertSame(['SWR-2026-0001', 'SWR-2026-0002', 'SWR-2026-0003'], $order([]));
        $this->assertSame(['SWR-2026-0003', 'SWR-2026-0002', 'SWR-2026-0001'], $order(['sort' => 'created_at', 'dir' => 'asc']));
        $this->assertSame(['SWR-2026-0001', 'SWR-2026-0003', 'SWR-2026-0002'], $order(['sort' => 'urgency', 'dir' => 'asc']));   // urgency is still sortable

        // The export and the print log follow the same order.
        $this->get(route('software-requests.manage.print'))
            ->assertInertia(fn ($p) => $p->where('requests.0.request_no', 'SWR-2026-0001')->where('requests.2.request_no', 'SWR-2026-0003'));
    }

    public function test_export_and_print_follow_filters_and_require_permission(): void
    {
        $this->make('SWR-2026-0001', ['title' => '=HYPERLINK("x")']);
        $this->make('SWR-2026-0002', ['title' => 'Plain', 'type' => 'new_module']);

        $this->actingAs(User::factory()->create(['account_type' => 'employee']))
            ->get(route('software-requests.manage.export'))->assertForbidden();
        $this->get(route('software-requests.manage.print'))->assertForbidden();

        $this->actingAs($this->admin());
        $csv = $this->get(route('software-requests.manage.export', ['type' => 'enhancement']))->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $body = $csv->streamedContent();
        $this->assertStringContainsString('SWR-2026-0001', $body);
        $this->assertStringNotContainsString('SWR-2026-0002', $body);
        $this->assertStringContainsString("'=HYPERLINK", $body); // formula neutralised

        $this->get(route('software-requests.manage.export', ['format' => 'xlsx']))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->get(route('software-requests.manage.print', ['type' => 'new_module']))
            ->assertInertia(fn ($p) => $p->component('SoftwareRequests/Manage/PrintLog')->has('requests', 1));
    }
}
