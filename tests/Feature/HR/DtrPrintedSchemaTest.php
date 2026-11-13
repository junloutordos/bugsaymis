<?php

namespace Tests\Feature\HR;

use App\Models\DocumentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DtrPrintedSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_printed_columns_exist(): void
    {
        foreach (['document_id', 'printed_filed_at', 'printed_received_at', 'printed_received_by', 'printed_attachments_complete', 'printed_receipt_note'] as $c) {
            $this->assertTrue(Schema::hasColumn('dtr_submissions', $c), $c);
        }
    }

    public function test_dtr_document_types_are_seeded_with_the_agreed_chains(): void
    {
        $t = DocumentType::where('code', 'DTR-T')->with('routingSteps')->firstOrFail();
        $nt = DocumentType::where('code', 'DTR-NT')->with('routingSteps')->firstOrFail();

        foreach ([$t, $nt] as $type) {
            $this->assertSame('sequential', $type->routing_type);
            $this->assertSame('internal', $type->applicable_to);
            $this->assertTrue($type->is_active);
            $this->assertTrue($type->routingSteps->every(fn ($s) => $s->step_kind === 'approval' && (int) $s->lead_time_hours === 48));
        }

        $this->assertSame(
            [['filer_academic_unit_head', null, 'Endorse'], ['filer_division_chief_or_ocd', null, 'Approve'], ['role', 'HR', 'Receive for payroll processing']],
            $t->routingSteps->map(fn ($s) => [$s->receiver_mode, $s->role_name, $s->decision_label])->all(),
        );
        $this->assertSame(
            [['filer_division_chief_or_ocd', null, 'Approve'], ['role', 'HR', 'Receive for payroll processing']],
            $nt->routingSteps->map(fn ($s) => [$s->receiver_mode, $s->role_name, $s->decision_label])->all(),
        );
    }

    public function test_reseeding_is_idempotent(): void
    {
        $migration = require base_path('database/migrations/2026_11_13_150100_seed_dtr_document_types.php');
        $migration->up();

        $this->assertSame(1, DocumentType::where('code', 'DTR-T')->count());
        $this->assertSame(3, DocumentType::where('code', 'DTR-T')->first()->routingSteps()->count());
    }
}
