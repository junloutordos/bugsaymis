<?php

namespace Tests\Feature\SoftwareRequests;

use App\Models\Role;
use App\Models\SoftwareRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PagesRenderTest extends TestCase
{
    use RefreshDatabase;

    private function request(User $owner, array $over = []): SoftwareRequest
    {
        return SoftwareRequest::create(array_merge([
            'request_no' => 'SWR-2026-0001', 'user_id' => $owner->id, 'type' => 'new_module', 'title' => 'Visitor logbook',
            'description' => 'Digital visitor logbook for the guard house.', 'status' => 'triaged', 'triage_status' => 'done',
            'triage' => ['summary' => 'Secret AI summary', 'effort' => 'M'], 'plan_md' => 'INTERNAL PLAN',
        ], $over));
    }

    public function test_requester_pages_render_without_leaking_ai_analysis_or_plan(): void
    {
        $owner = User::factory()->create(['account_type' => 'employee']);
        $r = $this->request($owner);
        $this->actingAs($owner);

        $this->get(route('software-requests.index'))->assertInertia(fn ($p) => $p->component('SoftwareRequests/Index')->has('requests', 1));
        $this->get(route('software-requests.create'))->assertInertia(fn ($p) => $p->component('SoftwareRequests/Create')->has('modules'));
        $this->get(route('software-requests.show', $r))->assertInertia(fn ($p) => $p
            ->component('SoftwareRequests/Show')
            ->where('request.request_no', 'SWR-2026-0001')
            ->missing('request.triage')
            ->missing('request.plan_md'));
    }

    public function test_requester_does_not_see_internal_triage_events(): void
    {
        $owner = User::factory()->create(['account_type' => 'employee']);
        $r = $this->request($owner);
        $r->events()->create(['type' => 'triaged']);
        $r->events()->create(['type' => 'submitted', 'user_id' => $owner->id]);

        $this->actingAs($owner)->get(route('software-requests.show', $r))
            ->assertInertia(fn ($p) => $p->has('request.events', 1)->where('request.events.0.type', 'submitted'));
    }

    public function test_admin_pages_render_with_analysis(): void
    {
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $r = $this->request(User::factory()->create(['account_type' => 'employee']));
        $this->actingAs($admin);

        $this->get(route('software-requests.manage.queue'))
            ->assertInertia(fn ($p) => $p->component('SoftwareRequests/Manage/Queue')->where('counts.review', 1)->has('requests.data', 1));
        $this->get(route('software-requests.manage.review', $r))
            ->assertInertia(fn ($p) => $p->component('SoftwareRequests/Manage/Review')->where('request.triage.summary', 'Secret AI summary')->where('decidable', true));
    }
}
