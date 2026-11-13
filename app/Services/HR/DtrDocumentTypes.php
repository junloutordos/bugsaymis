<?php

namespace App\Services\HR;

use App\Models\DocumentType;
use App\Models\DocumentTypeRoutingStep;

/**
 * The two Document Tracking types a printed DTR is filed under. Idempotent: a type is created if missing and its
 * steps are written only while it has none, so an administrator's later edits to the steps are never overwritten.
 */
class DtrDocumentTypes
{
    public const TEACHING = 'DTR-T';
    public const NON_TEACHING = 'DTR-NT';
    /** Filed only from My DTR, never from the general "new document" form. */
    public const CODES = [self::TEACHING, self::NON_TEACHING];

    private const DEFS = [
        self::TEACHING => [
            'name'  => 'DTR – Teaching',
            'steps' => [
                ['filer_academic_unit_head', null, 'Endorse', 'Endorse the DTR'],
                ['filer_division_chief_or_ocd', null, 'Approve', 'Approve the DTR'],
                ['role', 'HR', 'Receive for payroll processing', 'Receive the DTR for payroll processing'],
            ],
        ],
        self::NON_TEACHING => [
            'name'  => 'DTR – Non-Teaching',
            'steps' => [
                ['filer_division_chief_or_ocd', null, 'Approve', 'Approve the DTR'],
                ['role', 'HR', 'Receive for payroll processing', 'Receive the DTR for payroll processing'],
            ],
        ],
    ];

    public function ensure(): void
    {
        foreach (self::DEFS as $code => $def) {
            $type = DocumentType::firstOrCreate(['code' => $code], [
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

    /** The type a given employee category files under, created on demand. */
    public function typeFor(?string $empCategory): DocumentType
    {
        $this->ensure();
        $code = in_array($empCategory, DtrSubmissionService::TEACHING, true) ? self::TEACHING : self::NON_TEACHING;

        return DocumentType::where('code', $code)->with('routingSteps')->firstOrFail();
    }
}
