<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;

/** What a student sees about their Class Admission Slips — shared by AtlasGo (JSON) and the Student Portal (Inertia). */
class StudentAdmissionSlipView
{
    public const LABELS = [
        'absence' => 'Absence',
        'tardy' => 'Tardy',
        'cut_class' => 'Cut Class',
        'cutting_suspected' => 'Cut Class — for verification',
        'cutting' => 'Cut Class',
        'subject_absence' => 'Absent in subject',
        'subject_tardy' => 'Tardy in subject',
        'flag_ceremony_absence' => 'Absent from Flag Ceremony',
        'flag_ceremony_tardy' => 'Tardy to Flag Ceremony',
        'flag_retreat_absence' => 'Absent from Flag Retreat',
        'flag_retreat_tardy' => 'Tardy to Flag Retreat',
        'activity_absence' => 'Absent from an activity',
    ];

    public function __construct(private AdmissionSlipService $slips)
    {
    }

    public function overview(int $studentId): array
    {
        $needs = $this->slips->pendingForStudent($studentId);

        return [
            'needs_slip' => $needs->map(fn ($i) => [
                'item_key' => $i['item_key'],
                'date' => $i['date'],
                'infraction_type' => $i['infraction_type'],
                'label' => self::LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                'subjects' => $i['subjects'],
                'request_status' => $i['request_status'],
            ])->values(),
            'requests' => AdmissionSlipRequest::where('student_id', $studentId)->latest()->limit(50)->get()
                ->map(fn ($r) => $this->presentRequest($r))->values(),
            'slips' => AdmissionSlip::where('student_id', $studentId)->latest('issued_at')->limit(50)->get()
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'infraction_date' => $s->infraction_date->toDateString(),
                    'label' => self::LABELS[$s->infraction_type] ?? $s->infraction_type,
                    'excused_status' => $s->excused_status,
                    'issued_at' => $s->issued_at?->toIso8601String(),
                    'has_document' => (bool) $s->supporting_document_path,
                ])->values(),
            'badge' => $needs->whereNull('request_status')->count(),
        ];
    }

    public function presentRequest(AdmissionSlipRequest $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'reason' => $r->reason,
            'attachment_type' => $r->attachment_type,
            'has_document' => (bool) $r->supporting_document_path,
            'decision_note' => $r->decision_note,
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
            'items' => collect($r->items)->map(fn ($i) => [
                'date' => $i['date'],
                'label' => self::LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                'outcome' => $i['outcome'] ?? null,
                'note' => $i['note'] ?? null,
            ])->values(),
            'slip_ids' => $r->admission_slip_ids ?? [],
        ];
    }
}
