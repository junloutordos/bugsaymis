<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Services\DigitalSignatureService;
use App\Services\HomeroomAttendance\AdmissionSlipSigningService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AdmissionSlipSignatureController extends Controller
{
    private const ROLE_LABELS = [
        'registrar' => 'Registrar',
        'health' => 'Health Services Unit',
        'guidance' => 'Guidance Unit',
        'adviser' => 'Homeroom Adviser',
        'teacher' => 'Subject Teacher',
    ];

    public function __construct(private AdmissionSlipSigningService $signing)
    {
    }

    // ── GET /homeroom-attendance/signatures ────────────────────────────────────

    public function index()
    {
        $user = Auth::user();
        abort_unless($this->signing->isSignerAnywhere($user->id), 403, 'No admission slips are waiting for your signature.');

        $queue = $this->signing->queueFor($user->id);
        $present = function (AdmissionSlip $slip) use ($user) {
            $mine = collect($slip->signers)->firstWhere('user_id', $user->id) ?? ['roles' => [], 'subjects' => []];

            return [
                'id' => $slip->id,
                'student_name' => $slip->student
                    ? trim("{$slip->student->lastname}, {$slip->student->firstname} {$slip->student->middlename}")
                    : 'Unknown Student',
                'section' => $slip->section ? "Grade {$slip->section->levelid} - {$slip->section->sectionname}" : null,
                'infraction_type_label' => $slip->infraction_type_label,
                'offense_count' => $slip->offense_count,
                'offense_unit_label' => $slip->offense_unit_label,
                'excused_status' => $slip->excused_status,
                'infraction_date' => $slip->infraction_date?->toDateString(),
                'issued_at' => $slip->issued_at?->toDateString(),
                'roles' => collect($mine['roles'])->map(fn ($r) => self::ROLE_LABELS[$r] ?? $r)->values(),
                'subjects' => $mine['subjects'],
                'print_url' => route('homeroom-attendance.admission-slips.print', $slip),
            ];
        };

        return Inertia::render('HomeroomAttendance/AdmissionSlipSignatures', [
            'pending' => $queue['pending']->map($present)->values(),
            'signed' => $queue['signed']->map(fn ($pair) => $present($pair[0]) + [
                'signed_at' => $pair[1]->signed_at->toIso8601String(),
                'verification_token' => $pair[1]->verification_token,
            ])->values(),
            'hasPin' => ! empty($user->signature_pin),
            'hasSignatureImage' => ! empty($user->electronic_signature),
            'signatureUri' => app(DigitalSignatureService::class)->getSignatureDataUri($user),
        ]);
    }

    // ── POST /homeroom-attendance/signatures/sign ──────────────────────────────

    public function sign(Request $request)
    {
        $data = $request->validate([
            'slip_ids' => ['required', 'array', 'min:1', 'max:50'],
            'slip_ids.*' => ['integer'],
            'pin' => ['nullable', 'string', 'max:12'],
        ], [
            // The For Signatures page sends larger selections in chunks of 50; this only trips for other callers.
            'slip_ids.max' => 'Sign at most 50 slips per request.',
        ]);

        $signed = $this->signing->sign(Auth::user(), $data['slip_ids'], $data['pin'] ?? null);

        return response()->json([
            'signed' => $signed,
            'message' => count($signed) === 1 ? 'Slip signed.' : count($signed).' slips signed.',
        ]);
    }
}
