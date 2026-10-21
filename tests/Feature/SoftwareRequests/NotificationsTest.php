<?php

namespace Tests\Feature\SoftwareRequests;

use App\Jobs\SoftwareRequests\TriageSoftwareRequestJob;
use App\Mail\SoftwareRequestDecisionMail;
use App\Mail\SoftwareRequestManagerMail;
use App\Models\Role;
use App\Models\SoftwareRequest;
use App\Models\User;
use App\Services\SoftwareRequests\SoftwareRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee']);
    }

    private function admin(): User
    {
        $u = $this->employee();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u;
    }

    private function request(User $owner, string $status = 'triaged'): SoftwareRequest
    {
        return SoftwareRequest::create([
            'request_no' => 'SWR-2026-0001', 'user_id' => $owner->id, 'type' => 'new_module',
            'title' => 'Visitor logbook', 'description' => 'Digital visitor logbook for the guard house.',
            'status' => $status, 'triage_status' => 'done',
        ]);
    }

    public function test_submitting_notifies_managers_by_email_and_in_app(): void
    {
        Storage::fake('s3');
        Queue::fake([TriageSoftwareRequestJob::class]);
        Mail::fake();
        $admin = $this->admin();
        $requester = $this->employee();

        $this->actingAs($requester)->postJson(route('software-requests.store'), [
            'type' => 'new_module', 'title' => 'Visitor logbook', 'urgency' => 'high',
            'description' => 'We need a digital visitor logbook for the guard house with ID capture.',
            'attachments' => [],
        ])->assertOk();

        Mail::assertQueued(SoftwareRequestManagerMail::class, fn ($m) => $m->hasTo($admin->email));
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(0, $requester->notifications()->count());
    }

    public function test_requester_reply_to_needs_info_notifies_managers(): void
    {
        Queue::fake([TriageSoftwareRequestJob::class]);
        Mail::fake();
        $admin = $this->admin();
        $owner = $this->employee();
        $r = $this->request($owner, 'needs_info');

        app(SoftwareRequestService::class)->addRequesterComment($r, $owner, 'Here is the answer.');

        Mail::assertQueued(SoftwareRequestManagerMail::class, fn ($m) => $m->label === 'Requester replied');
        $this->assertSame(1, $admin->notifications()->count());
    }

    public function test_in_development_notifies_requester(): void
    {
        Mail::fake();
        $owner = $this->employee();
        $r = $this->request($owner, 'approved');

        app(SoftwareRequestService::class)->agentTransition($r, 'in_development', null);

        Mail::assertQueued(SoftwareRequestDecisionMail::class, fn ($m) => $m->label === 'In development');
        $this->assertSame(1, $owner->notifications()->count());
    }

    public function test_badge_counts_for_manager_and_requester(): void
    {
        $admin = $this->admin();
        $owner = $this->employee();
        $this->request($owner, 'triaged');
        SoftwareRequest::create([
            'request_no' => 'SWR-2026-0002', 'user_id' => $owner->id, 'type' => 'enhancement',
            'title' => 'Other', 'description' => 'Another request awaiting information.', 'status' => 'needs_info',
        ]);
        Cache::flush();

        $this->actingAs($admin)->get(route('software-requests.index'))
            ->assertInertia(fn ($p) => $p->where('softwareRequestQueueCount', 1)->where('softwareRequestMineCount', 0));

        Cache::flush();
        $this->actingAs($owner)->get(route('software-requests.index'))
            ->assertInertia(fn ($p) => $p->where('softwareRequestQueueCount', 0)->where('softwareRequestMineCount', 1));
    }
}
