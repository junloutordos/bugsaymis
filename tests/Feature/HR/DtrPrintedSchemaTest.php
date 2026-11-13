<?php

namespace Tests\Feature\HR;

use App\Models\DocumentType;
use App\Services\HR\DtrDocumentTypes;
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

    public function test_dtr_document_types_are_created_with_the_agreed_chains(): void
    {
        app(DtrDocumentTypes::class)->ensure();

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

    public function test_ensure_is_idempotent_and_keeps_admin_edited_steps(): void
    {
        $svc = app(DtrDocumentTypes::class);
        $svc->ensure();
        DocumentType::where('code', 'DTR-NT')->first()->routingSteps()->first()->update(['lead_time_hours' => 12]);
        $svc->ensure();

        $this->assertSame(1, DocumentType::where('code', 'DTR-T')->count());
        $this->assertSame(3, DocumentType::where('code', 'DTR-T')->first()->routingSteps()->count());
        $this->assertSame(12, (int) DocumentType::where('code', 'DTR-NT')->first()->routingSteps()->first()->lead_time_hours);
    }

    public function test_type_for_picks_teaching_by_category(): void
    {
        $svc = app(DtrDocumentTypes::class);

        $this->assertSame('DTR-T', $svc->typeFor('COS Teaching')->code);
        $this->assertSame('DTR-T', $svc->typeFor('Plantilla Teaching')->code);
        $this->assertSame('DTR-NT', $svc->typeFor('COS Non Teaching')->code);
        $this->assertSame('DTR-NT', $svc->typeFor('Plantilla Non-Teaching')->code);
    }
}
