<?php

namespace Tests\Feature\SoftwareRequests;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SoftwareRequest;
use App\Models\User;
use App\Services\SoftwareRequests\SoftwareRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteRequestTest extends TestCase
{
    use RefreshDatabase;

    private ?User $owner = null;

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u;
    }

    private function make(string $no, string $status = 'triaged'): SoftwareRequest
    {
        $this->owner ??= User::factory()->create(['account_type' => 'employee']);

        return SoftwareRequest::create([
            'request_no' => $no, 'user_id' => $this->owner->id, 'type' => 'enhancement',
            'title' => 'Title '.$no, 'description' => 'Desc', 'status' => $status, 'triage_status' => 'done',
        ]);
    }

    public function test_manager_delete_hides_the_request_but_keeps_the_record(): void
    {
        $r = $this->make('SWR-2026-0001');
        $this->actingAs($this->admin());

        $this->deleteJson(route('software-requests.manage.destroy', $r->id))->assertOk();

        $this->assertNotNull(SoftwareRequest::withTrashed()->find($r->id)->deleted_at);
        $this->get(route('software-requests.manage.queue', ['tab' => 'all']))
            ->assertInertia(fn ($p) => $p->where('requests.total', 0)->where('counts.all', 0)->where('counts.review', 0));
        $this->get(route('software-requests.manage.review', $r->id))->assertNotFound();
        $this->actingAs($this->owner)->get(route('software-requests.show', $r->id))->assertNotFound();
        $this->assertSame(1, AuditLog::where('action', 'software_request.deleted')->count());
    }

    public function test_only_a_manager_can_delete(): void
    {
        $r = $this->make('SWR-2026-0001');

        $this->actingAs($this->owner)->deleteJson(route('software-requests.manage.destroy', $r->id))->assertForbidden();
        $this->assertNotNull(SoftwareRequest::find($r->id));
    }

    public function test_work_in_development_or_released_cannot_be_deleted(): void
    {
        $building = $this->make('SWR-2026-0001', 'in_development');
        $shipped = $this->make('SWR-2026-0002', 'released');
        $this->actingAs($this->admin());

        foreach ([$building, $shipped] as $r) {
            $this->deleteJson(route('software-requests.manage.destroy', $r->id))->assertStatus(409);
            $this->assertNotNull(SoftwareRequest::find($r->id));
        }
        $this->get(route('software-requests.manage.queue', ['tab' => 'closed']))
            ->assertInertia(fn ($p) => $p->where('requests.data.0.deletable', false));
    }

    public function test_a_deleted_number_is_not_given_out_again(): void
    {
        $year = now()->format('Y');
        $r = $this->make("SWR-{$year}-0007");
        $this->actingAs($this->admin());
        $this->deleteJson(route('software-requests.manage.destroy', $r->id))->assertOk();

        $this->assertSame("SWR-{$year}-0008", app(SoftwareRequestService::class)->generateNo());
    }
    public function test_the_agent_no_longer_picks_up_a_deleted_request(): void
    {
        config(['services.software_requests.agent_token_hash' => hash('sha256', 'swr-test-token')]);
        $r = $this->make('SWR-2026-0001', 'approved');
        $this->actingAs($this->admin());
        $this->deleteJson(route('software-requests.manage.destroy', $r->id))->assertOk();
        $auth = ['Authorization' => 'Bearer swr-test-token'];

        $this->assertStringNotContainsString('SWR-2026-0001', $this->getJson('/api/software-requests-agent/queue', $auth)->assertOk()->getContent());
        $this->getJson('/api/software-requests-agent/SWR-2026-0001', $auth)->assertNotFound();
    }
}
