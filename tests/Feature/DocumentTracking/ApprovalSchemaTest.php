<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\DocumentTypeRoutingStep;
use App\Models\Planning\CalendarActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApprovalSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
    }

    public function test_new_columns_and_tables_exist_with_backwards_compatible_defaults(): void
    {
        $this->assertTrue(Schema::hasColumns('document_type_routing_steps', ['receiver_mode', 'step_kind', 'decision_label']));
        $this->assertTrue(Schema::hasColumns('document_routings', ['step_kind', 'step_label', 'decision']));
        $this->assertTrue(Schema::hasTable('document_co_proponents'));
        $this->assertTrue(Schema::hasTable('calendar_activity_co_proponents'));

        $type = DocumentType::create(['name' => 'Memo', 'code' => 'M', 'lead_time_hours' => 24, 'routing_type' => 'sequential']);
        $step = DocumentTypeRoutingStep::create(['document_type_id' => $type->id, 'step_order' => 1, 'action_required' => 'Review'])->fresh();

        $this->assertSame('user', $step->receiver_mode);
        $this->assertSame('action', $step->step_kind);
        $this->assertNull($step->decision_label);
    }

    public function test_steps_and_routings_accept_the_approval_fields(): void
    {
        $type = DocumentType::create(['name' => 'Proposal', 'code' => 'APR', 'lead_time_hours' => 24, 'routing_type' => 'sequential']);
        $step = DocumentTypeRoutingStep::create([
            'document_type_id' => $type->id, 'step_order' => 1, 'action_required' => 'Approve the proposal',
            'receiver_mode' => 'filer_division_chief', 'step_kind' => 'approval', 'decision_label' => 'Approve',
        ])->fresh();
        $this->assertSame('filer_division_chief', $step->receiver_mode);
        $this->assertSame('approval', $step->step_kind);

        $u = $this->user();
        $doc = Document::create(['tracking_no' => 'T', 'document_type_id' => $type->id, 'subject' => 's', 'origin_type' => 'internal', 'priority' => 'Normal', 'urgency' => 'Normal', 'overall_status' => 'In-Transit', 'created_by' => $u->id]);
        $r = DocumentRouting::create(['document_id' => $doc->id, 'sequence' => 1, 'sender_id' => $u->id, 'receiver_id' => $u->id, 'status' => 'Pending', 'step_kind' => 'approval', 'step_label' => 'Approve', 'decision' => 'approved'])->fresh();
        $this->assertSame('approval', $r->step_kind);
        $this->assertSame('Approve', $r->step_label);
        $this->assertSame('approved', $r->decision);
    }

    public function test_documents_and_calendar_entries_have_co_proponents(): void
    {
        $type = DocumentType::create(['name' => 'Proposal', 'code' => 'APR', 'lead_time_hours' => 24, 'routing_type' => 'sequential']);
        [$main, $co, $stranger] = [$this->user(), $this->user(), $this->user()];
        $doc = Document::create(['tracking_no' => 'T', 'document_type_id' => $type->id, 'subject' => 's', 'origin_type' => 'internal', 'priority' => 'Normal', 'urgency' => 'Normal', 'overall_status' => 'In-Transit', 'created_by' => $main->id]);

        $doc->coProponents()->attach($co->id);

        $this->assertTrue($doc->fresh()->isCoProponent($co));
        $this->assertFalse($doc->fresh()->isCoProponent($stranger));
        $this->assertFalse($doc->fresh()->isCoProponent($main));

        $activity = CalendarActivity::create(['kind' => 'activity', 'title' => 'Fair', 'status' => 'programmed', 'budget' => 1, 'budget_remaining' => 1, 'source' => 'planning', 'proponent_id' => $main->id]);
        $activity->coProponents()->attach($co->id);
        $this->assertSame([$co->id], $activity->fresh()->coProponents->pluck('id')->all());
    }
}
