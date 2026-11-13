<?php

namespace Tests\Feature\HR;

use App\Models\Document;
use App\Models\HR\DtrSubmission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DtrPrintedReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hr(): User
    {
        $p = Permission::firstOrCreate(['name' => 'hr.dtr.manage'], ['module' => 'DTR', 'description' => 'm']);
        $role = Role::create(['name' => 'HR_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $u = User::factory()->create();
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function filed(): DtrSubmission
    {
        $e = User::factory()->create(['emp_category' => 'COS Non Teaching', 'status' => 'active']);
        $type = \App\Models\DocumentType::create(['name' => 'T', 'code' => 'TT', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);
        $doc = Document::create(['tracking_no' => 'DOC-X', 'document_type_id' => $type->id, 'subject' => 's', 'priority' => 'Normal', 'urgency' => 'Normal',
            'origin_type' => 'internal', 'created_by' => $e->id, 'overall_status' => 'In-Transit']);

        return DtrSubmission::create(['user_id' => $e->id, 'group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15',
            'status' => 'submitted', 'document_id' => $doc->id, 'printed_filed_at' => now()]);
    }

    public function test_hr_records_the_receipt_and_can_edit_it(): void
    {
        $s = $this->filed();
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.dtr-submissions.printed-receipt', $s->id), [
            'received_at' => '2026-12-01 09:30', 'attachments_complete' => true, 'note' => 'Complete with travel order',
        ])->assertRedirect()->assertSessionHas('success');

        $s = $s->fresh();
        $this->assertSame('2026-12-01 09:30:00', $s->printed_received_at->format('Y-m-d H:i:s'));
        $this->assertSame($hr->id, (int) $s->printed_received_by);
        $this->assertTrue($s->printed_attachments_complete);
        $this->assertSame('Complete with travel order', $s->printed_receipt_note);

        $this->actingAs($hr)->post(route('hr.dtr-submissions.printed-receipt', $s->id), [
            'received_at' => '2026-12-02 08:00', 'attachments_complete' => false, 'note' => 'Missing leave form',
        ])->assertSessionHas('success');

        $s = $s->fresh();
        $this->assertSame('2026-12-02 08:00:00', $s->printed_received_at->format('Y-m-d H:i:s'));
        $this->assertFalse($s->printed_attachments_complete);
    }

    public function test_future_receipt_and_unfiled_submission_are_rejected(): void
    {
        $s = $this->filed();
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.dtr-submissions.printed-receipt', $s->id), ['received_at' => '2026-12-02 15:30', 'attachments_complete' => true])
            ->assertSessionHas('error');
        $this->assertNull($s->fresh()->printed_received_at);

        $unfiled = DtrSubmission::create(['user_id' => $s->user_id, 'group' => 'non_plantilla', 'date_from' => '2026-11-16', 'date_to' => '2026-11-30', 'status' => 'submitted']);
        $this->actingAs($hr)->post(route('hr.dtr-submissions.printed-receipt', $unfiled->id), ['received_at' => '2026-12-01 09:00', 'attachments_complete' => true])
            ->assertSessionHas('error');
        $this->assertNull($unfiled->fresh()->printed_received_at);
    }

    public function test_clear_restores_the_unreceived_state(): void
    {
        $s = $this->filed();
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.dtr-submissions.printed-receipt', $s->id), ['received_at' => '2026-12-01 09:30', 'attachments_complete' => true, 'note' => 'ok']);

        $this->actingAs($hr)->delete(route('hr.dtr-submissions.printed-receipt.clear', $s->id))->assertRedirect()->assertSessionHas('success');

        $s = $s->fresh();
        $this->assertNull($s->printed_received_at);
        $this->assertNull($s->printed_received_by);
        $this->assertNull($s->printed_attachments_complete);
        $this->assertNull($s->printed_receipt_note);
    }

    public function test_non_hr_is_forbidden(): void
    {
        $s = $this->filed();
        $someone = User::factory()->create();

        $this->actingAs($someone)->post(route('hr.dtr-submissions.printed-receipt', $s->id), ['received_at' => '2026-12-01 09:30', 'attachments_complete' => true])->assertForbidden();
        $this->actingAs($someone)->delete(route('hr.dtr-submissions.printed-receipt.clear', $s->id))->assertForbidden();
    }
}
