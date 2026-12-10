<?php

namespace Tests\Feature\Delegation;

use App\Models\AccessDelegation;
use App\Models\DelegationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DelegationSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function make(): DelegationRequest
    {
        return DelegationRequest::create([
            'request_no' => DelegationRequest::nextRequestNo(),
            'delegator_id' => User::factory()->create()->id,
            'delegate_id' => User::factory()->create()->id,
            'filed_by' => User::factory()->create()->id,
            'starts_on' => now()->addDay()->toDateString(),
            'ends_on' => now()->addDays(5)->toDateString(),
            'so_source' => DelegationRequest::SO_UPLOAD,
            'so_number' => 'SO-001',
            'status' => DelegationRequest::STATUS_PENDING_ACCEPTANCE,
        ]);
    }

    public function test_request_no_is_sequential_per_year(): void
    {
        $this->assertSame('DOA-'.now()->year.'-0001', $this->make()->request_no);
        $this->assertSame('DOA-'.now()->year.'-0002', $this->make()->request_no);
    }

    public function test_access_delegation_has_approvals_kind_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('access_delegations', ['kind', 'request_id', 'so_number', 'pause_delegator']));
    }

    public function test_approvals_module_is_not_in_manual_module_list(): void
    {
        $this->assertArrayNotHasKey('approvals', AccessDelegation::MODULES);
        $this->assertSame('approvals', AccessDelegation::MODULE_APPROVALS);
    }

    public function test_end_date_is_required_at_the_database_level(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);
        DelegationRequest::create([
            'request_no' => 'DOA-X-0001', 'delegator_id' => User::factory()->create()->id, 'delegate_id' => User::factory()->create()->id,
            'filed_by' => User::factory()->create()->id, 'starts_on' => now()->toDateString(), 'so_source' => 'upload', 'status' => 'pending_acceptance',
        ]);
    }
}
