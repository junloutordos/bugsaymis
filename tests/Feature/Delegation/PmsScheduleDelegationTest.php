<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\PMS;
use App\Models\Role;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

/** A delegate covering the Campus Director approves or declines a PMS schedule as themselves. */
class PmsScheduleDelegationTest extends TestCase
{
    use AssumesSignerPin, DelegationFixtures, RefreshDatabase;

    private User $ocd;
    private User $preparer;
    private PMS $pms;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['pms_schedules']]);
        $this->ocd = $this->emp();
        $this->ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD']));
        $this->ocd = $this->ocd->fresh();
        $this->preparer = $this->emp();
        $this->pms = PMS::create(['title' => 'Test PMS', 'frequency' => 'Bi-Annual', 'status' => 'Pending', 'approval_status' => 'pending', 'created_by' => $this->preparer->id]);
    }

    private function cover(User $delegate): void
    {
        $r = $this->acceptedRequest($this->ocd, $delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_delegate_approves_as_themselves(): void
    {
        $delegate = $this->emp();
        $this->cover($delegate);

        $this->actingAs($delegate)->postJson("/inbox/pms_schedules/{$this->pms->id}/approve");

        $this->assertSame('approved', $this->pms->fresh()->approval_status);
        $this->assertSame($delegate->id, (int) $this->pms->fresh()->approved_by);
        $this->assertSame(1, DelegationAction::where('delegate_id', $delegate->id)->where('action', 'approved')->count());
    }

    public function test_delegate_declines(): void
    {
        $delegate = $this->emp();
        $this->cover($delegate);

        $this->actingAs($delegate)->postJson("/inbox/pms_schedules/{$this->pms->id}/decline", ['reason' => 'Move the Q2 date']);

        $this->assertSame('declined', $this->pms->fresh()->approval_status);
        $this->assertSame(1, DelegationAction::where('action', 'declined')->count());
    }

    public function test_the_preparer_cannot_approve_their_own_schedule_by_proxy_and_strangers_are_refused(): void
    {
        $this->cover($this->preparer);

        $this->actingAs($this->preparer)->postJson("/inbox/pms_schedules/{$this->pms->id}/approve")->assertForbidden();
        $this->actingAs($this->emp())->postJson("/inbox/pms_schedules/{$this->pms->id}/approve")->assertForbidden();
        $this->assertSame('pending', $this->pms->fresh()->approval_status);
    }
}
