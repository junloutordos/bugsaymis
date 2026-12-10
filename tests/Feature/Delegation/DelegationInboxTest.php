<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationRequest;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class DelegationInboxTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
    }

    private function tab($user): ?array
    {
        return collect((new ApprovalInboxService($user))->getPendingItems())->firstWhere('type', 'delegation_requests');
    }

    public function test_administrator_sees_requests_awaiting_review_with_a_link_to_the_review_page(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest();

        $tab = $this->tab($admin);

        $this->assertSame(1, $tab['count']);
        $item = $tab['items'][0];
        $this->assertSame($r->request_no, $item['reference_no']);
        $this->assertSame($r->delegator->name, $item['requester_name']);
        $this->assertTrue($item['review_only']);
        $this->assertSame(route('delegation.requests.show', $r), $item['view_url']);
        $this->assertStringContainsString('SO-2026-014', $item['summary']);
    }

    public function test_requests_not_yet_accepted_or_already_decided_are_not_listed(): void
    {
        $admin = $this->admin();
        $this->filedRequest();

        $this->assertNull($this->tab($admin));
    }

    public function test_non_administrators_never_see_the_tab(): void
    {
        $this->acceptedRequest();

        $this->assertNull($this->tab($this->approver()));
    }
}
