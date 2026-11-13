<?php

use App\Models\DocumentType;
use App\Models\DocumentTypeRoutingStep;
use Illuminate\Database\Migrations\Migration;

/** The two Document Tracking types a printed DTR is filed under. Idempotent; steps are only written for a type that has none. */
return new class extends Migration
{
    private const TYPES = [
        'DTR-T' => [
            'name'  => 'DTR – Teaching',
            'steps' => [
                ['filer_academic_unit_head', null, 'Endorse', 'Endorse the DTR'],
                ['filer_division_chief_or_ocd', null, 'Approve', 'Approve the DTR'],
                ['role', 'HR', 'Receive for payroll processing', 'Receive the DTR for payroll processing'],
            ],
        ],
        'DTR-NT' => [
            'name'  => 'DTR – Non-Teaching',
            'steps' => [
                ['filer_division_chief_or_ocd', null, 'Approve', 'Approve the DTR'],
                ['role', 'HR', 'Receive for payroll processing', 'Receive the DTR for payroll processing'],
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $code => $def) {
            $type = DocumentType::updateOrCreate(['code' => $code], [
                'name' => $def['name'], 'description' => 'Printed, signed DTR routed for approval and payroll processing.',
                'lead_time_hours' => 48, 'is_active' => true, 'routing_type' => 'sequential', 'applicable_to' => 'internal', 'requires_calendar' => false,
            ]);

            if ($type->routingSteps()->exists()) {
                continue;
            }
            foreach ($def['steps'] as $i => [$mode, $role, $label, $action]) {
                DocumentTypeRoutingStep::create([
                    'document_type_id' => $type->id, 'step_order' => $i + 1, 'action_required' => $action, 'lead_time_hours' => 48,
                    'is_required' => true, 'receiver_mode' => $mode, 'role_name' => $role, 'step_kind' => 'approval', 'decision_label' => $label,
                ]);
            }
        }
    }

    public function down(): void
    {
        $types = DocumentType::whereIn('code', array_keys(self::TYPES))->get();
        foreach ($types as $type) {
            if (! $type->documents()->exists()) {
                $type->routingSteps()->delete();
                $type->delete();
            }
        }
    }
};
