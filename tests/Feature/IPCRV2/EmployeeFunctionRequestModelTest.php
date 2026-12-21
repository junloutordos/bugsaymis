<?php

namespace Tests\Feature\IPCRV2;

use App\Models\EmployeeFunctionRequest;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeFunctionRequestModelTest extends TestCase
{
    use RefreshDatabase;

    private function record(string $status): IpcrV2Record
    {
        $period = IPCRRatingPeriod::firstOrCreate(['label' => 'x'], ['year' => 2026, 'semester' => 1, 'status' => 'open']);

        return IpcrV2Record::create(['user_id' => User::factory()->create()->id, 'rating_period_id' => $period->id, 'status' => $status]);
    }

    public function test_targets_editable_only_in_the_three_editable_statuses(): void
    {
        $editable = ['New Target', 'For Review', 'Returned for Revision'];
        $all = ['New Target', 'For Review', 'Returned for Revision', 'Targets Approved', 'Submitted for Rating', 'Rated & For PMT Review',
            'Submitted to HR', 'Submitted to PMT', 'PMT Returned for Revision', 'Approved by PMT', 'Director Signed'];

        foreach ($all as $status) {
            $this->assertSame(in_array($status, $editable, true), $this->record($status)->targetsEditable(), $status);
            IpcrV2Record::query()->delete();
        }
    }

    public function test_request_casts_and_relations(): void
    {
        $record = $this->record('New Target');
        $r = EmployeeFunctionRequest::create([
            'user_id' => $record->user_id, 'ipcr_v2_id' => $record->id, 'action' => EmployeeFunctionRequest::ACTION_ADD,
            'function_type' => 'support', 'label' => 'Inventory', 'work_distribution_plan_ids' => [1, 2],
            'reason' => 'Because', 'status' => EmployeeFunctionRequest::STATUS_PENDING,
        ]);

        $this->assertSame([1, 2], $r->fresh()->work_distribution_plan_ids);
        $this->assertTrue($r->isPending());
        $this->assertSame($record->user_id, $r->employee->id);
        $this->assertSame($record->id, $r->ipcr->id);
        $this->assertSame(1, EmployeeFunctionRequest::pending()->count());
    }
}
