<?php

namespace Tests\Feature\SoftwareRequests;

use App\Jobs\SoftwareRequests\TriageSoftwareRequestJob;
use App\Mail\SoftwareRequestDecisionMail;
use App\Models\Role;
use App\Models\SoftwareRequest;
use App\Models\User;
use Database\Seeders\SoftwareRequestPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReviewDecisionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u;
    }

    private function triaged(?User $owner = null, string $status = 'triaged'): SoftwareRequest
    {
        return SoftwareRequest::create([
            'request_no' => 'SWR-2026-0001', 'user_id' => ($owner ?? User::factory()->create(['account_type' => 'employee']))->id,
            'type' => 'new_module', 'title' => 'Visitor logbook', 'description' => 'Digital visitor logbook for the guard house.',
            'status' => $status, 'triage_status' => 'done', 'triage' => ['summary' => 's', 'effort' => 'M'],
        ]);
    }

    public function test_non_admin_is_forbidden_on_every_manage_route(): void
    {
        $r = $this->triaged();
        $mis = User::factory()->create(['account_type' => 'employee']);
        $this->actingAs($mis);

        $this->get(route('software-requests.manage.queue'))->assertForbidden();
        $this->get(route('software-requests.manage.review', $r))->assertForbidden();
        $this->putJson(route('software-requests.manage.plan', $r), ['plan_md' => 'x'])->assertForbidden();
        $this->postJson(route('software-requests.manage.decision', $r), ['action' => 'approve'])->assertForbidden();
        $this->postJson(route('software-requests.manage.retriage', $r))->assertForbidden();
        $this->get(route('software-requests.manage.spec', $r))->assertForbidden();
    }

    public function test_permission_seeder_grants_manage_to_administrator_only(): void
    {
        $admin = Role::firstOrCreate(['name' => 'Administrator']);
        $mis = Role::firstOrCreate(['name' => 'MIS']);

        $this->seed(SoftwareRequestPermissionSeeder::class);

        $this->assertTrue($admin->permissions()->where('name', 'software-requests.manage')->exists());
        $this->assertFalse($mis->permissions()->where('name', 'software-requests.manage')->exists());
    }

    public function test_approve_saves_plan_records_decision_and_queues_mail(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $r = $this->triaged();

        $this->actingAs($admin)->postJson(route('software-requests.manage.decision', $r), [
            'action' => 'approve', 'plan_md' => '1. Build it', 'note' => 'Go ahead',
        ])->assertOk();

        $r->refresh();
        $this->assertSame('approved', $r->status);
        $this->assertSame($admin->id, $r->decided_by);
        $this->assertSame('1. Build it', $r->plan_md);
        $this->assertSame('approved', $r->events->last()->type);
        Mail::assertQueued(SoftwareRequestDecisionMail::class);
    }

    public function test_decline_and_needs_info_require_a_note(): void
    {
        Mail::fake();
        $r = $this->triaged();
        $this->actingAs($this->admin());

        $this->postJson(route('software-requests.manage.decision', $r), ['action' => 'decline'])->assertStatus(422);
        $this->postJson(route('software-requests.manage.decision', $r), ['action' => 'needs_info', 'note' => ' '])->assertStatus(422);
        $this->assertSame('triaged', $r->fresh()->status);

        $this->postJson(route('software-requests.manage.decision', $r), ['action' => 'decline', 'note' => 'Out of scope'])->assertOk();
        $this->assertSame('declined', $r->fresh()->status);
    }

    public function test_second_decision_on_a_decided_request_is_a_no_op(): void
    {
        Mail::fake();
        $r = $this->triaged();
        $this->actingAs($this->admin());

        $this->postJson(route('software-requests.manage.decision', $r), ['action' => 'approve'])->assertOk();
        $this->postJson(route('software-requests.manage.decision', $r), ['action' => 'decline', 'note' => 'changed my mind'])->assertStatus(409);

        $this->assertSame('approved', $r->fresh()->status);
        Mail::assertQueued(SoftwareRequestDecisionMail::class, 1);
    }

    public function test_requester_comment_on_a_needs_info_request_resubmits_and_retriages(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['account_type' => 'employee']);
        $r = $this->triaged($owner, 'needs_info');

        $this->actingAs($owner)->postJson(route('software-requests.comments.store', $r), ['body' => 'Here are the answers.'])->assertOk();

        $r->refresh();
        $this->assertSame('submitted', $r->status);
        $this->assertSame('pending', $r->triage_status);
        Queue::assertPushed(TriageSoftwareRequestJob::class);
    }

    public function test_retriage_resets_state_and_dispatches_job(): void
    {
        Queue::fake();
        $r = $this->triaged();

        $this->actingAs($this->admin())->postJson(route('software-requests.manage.retriage', $r))->assertOk();

        $this->assertSame('pending', $r->fresh()->triage_status);
        Queue::assertPushed(TriageSoftwareRequestJob::class, fn ($j) => $j->requestId === $r->id);
    }

    public function test_admin_can_open_queue_review_and_download_spec(): void
    {
        $r = $this->triaged();
        $this->actingAs($this->admin());

        $this->get(route('software-requests.manage.queue'))->assertOk();
        $this->get(route('software-requests.manage.review', $r))->assertOk();
        $this->get(route('software-requests.manage.spec', $r))->assertOk()->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');
    }

    public function test_retriage_is_refused_once_the_request_is_decided(): void
    {
        Queue::fake();
        $r = $this->triaged(null, 'approved');

        $this->actingAs($this->admin())->postJson(route('software-requests.manage.retriage', $r))->assertStatus(409);

        Queue::assertNothingPushed();
    }
}
