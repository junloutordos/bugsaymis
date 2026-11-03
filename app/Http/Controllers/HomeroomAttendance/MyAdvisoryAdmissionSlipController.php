<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\PersonNameFormatter;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class MyAdvisoryAdmissionSlipController extends Controller
{
    public function __construct(
        private RosterService $roster,
        private PersonNameFormatter $names,
    ) {}

    // ── GET /homeroom-attendance/my-advisory/admission-slips ────────────────
    // Read-only: slips issued by the Registrar, plus student requests still
    // awaiting the Registrar, for the adviser's OWN advisory section(s) only
    // (same scope as My Advisory — no grade-wide coordinator range).

    public function index()
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $sections = $this->roster->myAdvisorySections($user, $term->id, $sy->id);
        abort_if($sections->isEmpty(), 403, 'You have no advisory section assigned.');

        $sectionIds = $sections->pluck('id')->all();

        $issued = AdmissionSlip::whereIn('section_id', $sectionIds)
            ->with(['student', 'issuedBy'])
            ->latest('issued_at')
            ->get()
            ->map(fn (AdmissionSlip $slip) => [
                'id' => $slip->id,
                'section_id' => $slip->section_id,
                'student_name' => $slip->student
                    ? trim("{$slip->student->lastname}, {$slip->student->firstname} {$slip->student->middlename}")
                    : 'Unknown Student',
                'infraction_date' => $slip->infraction_date->toDateString(),
                'infraction_type_label' => $slip->infraction_type_label,
                'offense_count' => $slip->offense_count,
                'offense_unit_label' => $slip->offense_unit_label,
                'excused_status' => $slip->excused_status,
                'unexcused_reason_label' => $slip->unexcused_reason_label,
                'reason' => $slip->reason,
                'subjects' => collect($slip->subjects_snapshot)->pluck('subject_name')->filter()->unique()->values(),
                'attachment_type_label' => $slip->attachment_type_label,
                'issued_at' => $slip->issued_at?->toDateString(),
                'corrected_at' => $slip->corrected_at?->toDateString(),
                'issued_by' => $slip->issuedBy ? $this->names->formal($slip->issuedBy) : null,
                'print_url' => route('homeroom-attendance.admission-slips.print', $slip),
                'document_url' => $slip->supporting_document_path
                    ? route('homeroom-attendance.admission-slips.document', $slip)
                    : null,
            ])->values();

        $requests = AdmissionSlipRequest::pending()
            ->whereIn('section_id', $sectionIds)
            ->with('student')
            ->oldest()
            ->get()
            ->map(fn (AdmissionSlipRequest $r) => [
                'id' => $r->id,
                'section_id' => $r->section_id,
                'student_name' => $r->student
                    ? trim("{$r->student->lastname}, {$r->student->firstname}")
                    : 'Unknown Student',
                'reason' => $r->reason,
                'attachment_type_label' => AdmissionSlip::ATTACHMENT_TYPE_LABELS[$r->attachment_type] ?? null,
                'created_at' => $r->created_at?->toDateString(),
                'items' => collect($r->items)->map(fn ($i) => [
                    'date' => $i['date'],
                    'label' => AdmissionSlip::INFRACTION_TYPE_LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                ])->values(),
            ])->values();

        return Inertia::render('HomeroomAttendance/MyAdvisoryAdmissionSlips', [
            'sections' => $sections->map(fn (Section $s) => ['id' => $s->id, 'name' => $s->sectionname, 'level' => $s->levelid])->values(),
            'issued' => $issued,
            'requests' => $requests,
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }
}
