<?php

namespace App\Http\Controllers\ResidenceHall;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResidenceHall\StoreClinicReferralRequest;
use App\Models\ResidenceHall\RhClinicReferral;
use App\Models\ResidenceHall\RhClinicReferralEvent;
use App\Models\ResidenceHall\RhClinicReferrer;
use App\Services\ResidenceHall\ClinicReferralService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Mpdf\Mpdf;

/**
 * SWR-2026-0017 — Dormers Clinic Referral. Thin controller; the workflow lives in ClinicReferralService.
 * Every lookup goes through RhClinicReferral::visibleTo() so a referral the user may not see is a 404.
 */
class RhClinicReferralController extends Controller
{
    private const PER_PAGE = 15;

    public function __construct(private ClinicReferralService $service) {}

    // ── List ─────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user = $request->user();

        $filters = [
            'status'    => $request->has('status') ? (string) $request->query('status') : $this->defaultTab($user),
            'search'    => trim((string) $request->query('search', '')),
            'date_from' => $request->query('date_from') ?: null,
            'date_to'   => $request->query('date_to') ?: null,
            'hall'      => in_array($request->query('hall'), ['BRH', 'GRH'], true) ? $request->query('hall') : null,
            'nurse_id'  => $request->query('nurse_id') ? (int) $request->query('nurse_id') : null,
        ];

        $base = RhClinicReferral::visibleTo($user)
            ->when($filters['search'] !== '', function ($q) use ($filters) {
                $like = '%' . $filters['search'] . '%';
                $q->where(fn ($w) => $w->where('student_name', 'like', $like)
                    ->orWhere('reference_no', 'like', $like)
                    ->orWhere('referred_by_name', 'like', $like));
            })
            ->when($filters['date_from'], fn ($q, $d) => $q->where('referred_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($filters['date_to'], fn ($q, $d) => $q->where('referred_at', '<=', Carbon::parse($d)->endOfDay()))
            ->when($filters['hall'], fn ($q, $h) => $q->where('residence_hall', $h))
            ->when($filters['nurse_id'], fn ($q, $n) => $q->where('referred_to_user_id', $n));

        $counts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $page = (clone $base)
            ->with('referredToUser:id,name')
            ->when(in_array($filters['status'], RhClinicReferral::STATUSES, true), fn ($q) => $q->where('status', $filters['status']))
            ->orderByDesc('referred_at')->orderByDesc('id')
            ->paginate(\App\Support\PerPage::resolve(self::PER_PAGE))
            ->withQueryString()
            ->through(fn (RhClinicReferral $r) => $this->row($r));

        return Inertia::render('ResidenceHall/ClinicReferrals/Index', [
            'referrals' => $page,
            'counts'    => [
                'pending'      => (int) ($counts[RhClinicReferral::PENDING] ?? 0),
                'acknowledged' => (int) ($counts[RhClinicReferral::ACKNOWLEDGED] ?? 0),
                'concurred'    => (int) ($counts[RhClinicReferral::CONCURRED] ?? 0),
            ],
            'filters'   => $filters,
            'nurses'    => $this->service->nurses(),
            'referrers' => $user->hasPermission('rh.clinic-referrals.manage')
                ? RhClinicReferrer::orderBy('role_label')->orderBy('name')->get()
                : [],
            'can'       => $this->can($user),
            'myHall'    => $user->rh_hall ?: null,
        ]);
    }

    // ── Form 1 ───────────────────────────────────────────────────────────────

    public function create(Request $request)
    {
        $user = $request->user();

        return Inertia::render('ResidenceHall/ClinicReferrals/Create', [
            'nurses'    => $this->service->nurses(),
            'referrers' => $this->service->referrers($user->rh_hall ?: null),
            'now'       => now()->format('Y-m-d\TH:i'),
            'limits'    => [
                'photos'        => ClinicReferralService::MAX_PHOTOS,
                'backdate_days' => ClinicReferralService::BACKDATE_LIMIT_DAYS,
            ],
            'canViewList' => $user->hasAnyPermission([
                'rh.clinic-referrals.view-own', 'rh.clinic-referrals.view-all', 'rh.clinic-referrals.submit',
            ]),
        ]);
    }

    public function dormers(Request $request)
    {
        return response()->json($this->service->searchDormers($request->user(), (string) $request->query('q', '')));
    }

    public function store(StoreClinicReferralRequest $request)
    {
        $created = $this->service->submit($request->user(), [
            'referred_at'         => $request->referredAt(),
            'referred_by_type'    => $request->input('referred_by_type'),
            'referrer_id'         => $request->input('referrer_id'),
            'referred_to_user_id' => $request->input('referred_to_user_id'),
            'entries'             => $request->input('entries'),
        ]);

        $n = $created->count();

        return redirect()->route('rh.clinic-referrals.index', ['status' => 'pending'])
            ->with('success', $n === 1
                ? "Referral {$created->first()->reference_no} filed. The Clinic Nurse will be notified at 8:00 AM."
                : "{$n} referrals filed. The Clinic Nurse will be notified at 8:00 AM.");
    }

    // ── Detail ───────────────────────────────────────────────────────────────

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $ref  = RhClinicReferral::visibleTo($user)
            ->with(['referredToUser:id,name', 'acknowledger:id,name', 'concurrer:id,name', 'submitter:id,name', 'events.user:id,name'])
            ->findOrFail($id);

        $this->service->logView($ref, $user);

        $isNurse = $user->hasPermission('rh.clinic-referrals.acknowledge')
            && $ref->referred_to_user_id === $user->id && $ref->submitted_by !== $user->id;
        $isChief = $user->hasPermission('rh.clinic-referrals.concur')
            && ! in_array($user->id, [$ref->submitted_by, $ref->acknowledged_by], true);

        return Inertia::render('ResidenceHall/ClinicReferrals/Show', [
            'referral' => $this->detail($ref),
            // Who opened or exported the record is audit information for the dormitory manager and admins only.
            'events'   => $ref->events
                ->reject(fn ($e) => in_array($e->action, ['viewed', 'exported'], true)
                    && ! $user->isSuperAdmin() && ! $user->hasPermission('rh.clinic-referrals.view-all'))
                ->map(fn ($e) => [
                'id'          => $e->id,
                'action'      => $e->action,
                'from_status' => $e->from_status,
                'to_status'   => $e->to_status,
                'note'        => $e->note,
                'user_name'   => $e->user?->name,
                'created_at'  => $e->created_at?->toIso8601String(),
            ])->values(),
            'nurses'   => $this->service->nurses(),
            'hasPin'   => ! empty($user->signature_pin),
            'can'      => [
                ...$this->can($user),
                'edit'        => $this->service->canEdit($user, $ref),
                'addendum'    => $this->service->canAddend($user, $ref),
                'acknowledge' => $isNurse && $ref->isPending(),
                'concur'      => $isChief && $ref->status === RhClinicReferral::ACKNOWLEDGED,
            ],
        ]);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'referred_at'         => ['required', 'date_format:Y-m-d\TH:i'],
            'complaints'          => ['required', 'string', 'max:2000'],
            'intervention'        => ['required', 'string', 'max:2000'],
            'remarks'             => ['nullable', 'string', 'max:2000'],
            'referred_to_user_id' => ['required', 'integer'],
        ]);

        $at = Carbon::createFromFormat('Y-m-d\TH:i', $data['referred_at'], config('app.timezone'));
        if ($at->gt(now()->addMinutes(5))) {
            return back()->withErrors(['referred_at' => 'The date and time cannot be in the future.']);
        }
        $data['referred_at'] = $at;

        $this->service->update($request->user(), $id, $data);

        return back()->with('success', 'Referral updated.');
    }

    public function addendum(Request $request, int $id)
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->service->addAddendum($request->user(), $id, $data['note']);

        return back()->with('success', 'Addendum added.');
    }

    public function acknowledge(Request $request, int $id)
    {
        $data = $request->validate(['remarks' => ['nullable', 'string', 'max:2000'], 'pin' => ['nullable', 'string', 'max:10']]);
        $this->service->acknowledge($request->user(), $id, $data['remarks'] ?? null, $data['pin'] ?? null);

        return back()->with('success', 'Referral acknowledged.');
    }

    public function concur(Request $request, int $id)
    {
        $data = $request->validate(['remarks' => ['nullable', 'string', 'max:2000'], 'pin' => ['nullable', 'string', 'max:10']]);
        $this->service->concur($request->user(), $id, $data['remarks'] ?? null, $data['pin'] ?? null);

        return back()->with('success', 'Referral concurred. The record is complete.');
    }

    /** Private S3 photo, streamed only to someone who may see the referral. */
    public function photo(Request $request, int $id, int $index)
    {
        $ref = RhClinicReferral::visibleTo($request->user())->findOrFail($id);
        $key = ($ref->photo_keys ?? [])[$index] ?? null;
        abort_unless($key && str_starts_with($key, "rh/clinic-referrals/{$ref->id}/") && Storage::disk('s3')->exists($key), 404);

        $mime = match (strtolower(pathinfo($key, PATHINFO_EXTENSION))) {
            'png'   => 'image/png',
            'webp'  => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->stream(function () use ($key) {
            $stream = Storage::disk('s3')->readStream($key);
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type'           => $mime,
            'Cache-Control'          => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ── Print / export ───────────────────────────────────────────────────────

    public function pdf(Request $request, int $id)
    {
        $user = $request->user();
        $ref  = RhClinicReferral::visibleTo($user)
            ->with(['referredToUser:id,name', 'acknowledger:id,name', 'concurrer:id,name'])
            ->findOrFail($id);

        $this->service->log($ref, $user, 'exported', $ref->status, $ref->status, 'Single referral PDF');

        $html = view('residence-hall.clinic-referral', ['r' => $ref])->render();

        return $this->pdfResponse($html, "Clinic-Referral-{$ref->reference_no}.pdf", 'A4', 'P');
    }

    public function register(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'month'  => ['required', 'date_format:Y-m'],
            'hall'   => ['nullable', Rule::in(['BRH', 'GRH'])],
            'format' => ['nullable', Rule::in(['pdf', 'csv'])],
        ]);

        $start = Carbon::createFromFormat('Y-m', $data['month'], config('app.timezone'))->startOfMonth();
        $rows  = RhClinicReferral::visibleTo($user)
            ->with(['referredToUser:id,name', 'acknowledger:id,name', 'concurrer:id,name'])
            ->whereBetween('referred_at', [$start, $start->copy()->endOfMonth()])
            ->when($data['hall'] ?? null, fn ($q, $h) => $q->where('residence_hall', $h))
            ->orderBy('referred_at')->orderBy('id')
            ->get();

        // Bulk export of health data is traceable per referral.
        if ($rows->isNotEmpty()) {
            RhClinicReferralEvent::insert($rows->map(fn ($r) => [
                'rh_clinic_referral_id' => $r->id, 'user_id' => $user->id, 'action' => 'exported',
                'from_status' => $r->status, 'to_status' => $r->status,
                'note' => 'Monthly register ' . $data['month'], 'ip_address' => $request->ip(),
                'created_at' => now(),
            ])->all());
        }

        $name = 'Clinic-Referral-Register-' . $data['month'] . (($data['hall'] ?? null) ? '-' . $data['hall'] : '');

        if (($data['format'] ?? 'pdf') === 'csv') {
            return $this->csv($rows, $name . '.csv');
        }

        $html = view('residence-hall.clinic-referral-register', [
            'rows'  => $rows, 'month' => $start, 'hall' => $data['hall'] ?? null,
        ])->render();

        return $this->pdfResponse($html, $name . '.pdf', 'A4', 'L');
    }

    private function pdfResponse(string $html, string $filename, string $format, string $orientation)
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => $format, 'orientation' => $orientation,
            'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 14,
            'default_font' => 'dejavusans', 'default_font_size' => 9,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle($filename);
        $mpdf->SetAuthor(config('app.agency_name', config('app.name')));
        $mpdf->SetFooter('CONFIDENTIAL — contains student health information|Page {PAGENO} of {nbpg}|Printed {DATE j M Y}');
        $mpdf->WriteHTML($html);

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    private function csv($rows, string $filename)
    {
        // Spreadsheet formula injection guard: free text never starts with = + - @ in a cell.
        $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;

        return response()->streamDownload(function () use ($rows, $safe) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Reference', 'Date', 'Time', 'Name of Dormer', 'Grade & Section', 'Hall', 'Complaints / Symptoms',
                'Medication Given / Intervention Done', 'Referred by', 'Referred to Clinic Nurse', 'Remarks', 'Status',
                'Acknowledged by', 'Acknowledged at', 'Nurse Remarks', 'Concurred by', 'Concurred at', 'SSD Chief Remarks']);
            foreach ($rows as $r) {
                fputcsv($out, array_map($safe, [
                    $r->reference_no, $r->referred_at->format('Y-m-d'), $r->referred_at->format('H:i'), $r->student_name,
                    $r->grade_section, $r->residence_hall, $r->complaints, $r->intervention, $r->referred_by_name,
                    $r->referredToUser?->name, $r->remarks, ucfirst($r->status),
                    $r->acknowledger?->name, $r->acknowledged_at?->format('Y-m-d H:i'), $r->acknowledgment_remarks,
                    $r->concurrer?->name, $r->concurred_at?->format('Y-m-d H:i'), $r->concurrence_remarks,
                ]));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    // ── "Referred by" names (MIS) ────────────────────────────────────────────

    public function referrerStore(Request $request)
    {
        RhClinicReferrer::create($this->referrerData($request));

        return back()->with('success', 'Name added.');
    }

    public function referrerUpdate(Request $request, RhClinicReferrer $referrer)
    {
        $referrer->update($this->referrerData($request));

        return back()->with('success', 'Name updated.');
    }

    private function referrerData(Request $request): array
    {
        $data = $request->validate([
            'name'           => ['required', 'string', 'max:150'],
            'role_label'     => ['required', Rule::in(['Dorm Manager', 'Dorm Staff', 'Dorm Volunteer'])],
            'residence_hall' => ['nullable', Rule::in(['BRH', 'GRH'])],
            'is_active'      => ['required', 'boolean'],
        ]);
        $data['name'] = trim($data['name']);

        return $data;
    }

    // ── Presenters ───────────────────────────────────────────────────────────

    private function defaultTab($user): string
    {
        if ($user->isSuperAdmin() || $user->hasAnyPermission(['rh.clinic-referrals.view-all', 'rh.clinic-referrals.view-own', 'rh.clinic-referrals.submit'])) {
            return '';
        }
        if ($user->hasPermission('rh.clinic-referrals.acknowledge')) {
            return RhClinicReferral::PENDING;
        }

        return $user->hasPermission('rh.clinic-referrals.concur') ? RhClinicReferral::ACKNOWLEDGED : '';
    }

    private function can($user): array
    {
        return [
            'submit'      => $user->hasPermission('rh.clinic-referrals.submit'),
            'viewAll'     => $user->hasPermission('rh.clinic-referrals.view-all'),
            'export'      => $user->hasPermission('rh.clinic-referrals.export'),
            'manage'      => $user->hasPermission('rh.clinic-referrals.manage'),
        ];
    }

    private function row(RhClinicReferral $r): array
    {
        return [
            'id'               => $r->id,
            'reference_no'     => $r->reference_no,
            'student_name'     => $r->student_name,
            'grade_section'    => $r->grade_section,
            'hall'             => $r->residence_hall,
            'referred_at'      => $r->referred_at?->toIso8601String(),
            'complaints'       => Str::limit($r->complaints, 110),
            'referred_by_name' => $r->referred_by_name,
            'nurse_name'       => $r->referredToUser?->name,
            'status'           => $r->status,
            'age_hours'        => max(0, (int) $r->referred_at->diffInHours(now())),
            'photo_count'      => count($r->photo_keys ?? []),
        ];
    }

    private function detail(RhClinicReferral $r): array
    {
        return [
            ...$this->row($r),
            'complaints'               => $r->complaints,
            'intervention'             => $r->intervention,
            'remarks'                  => $r->remarks,
            'referred_at_input'        => $r->referred_at?->format('Y-m-d\TH:i'),
            'referred_to_user_id'      => $r->referred_to_user_id,
            'submitted_by_name'        => $r->submitter?->name,
            'photos'                   => collect($r->photo_keys ?? [])->keys()
                ->map(fn ($i) => route('rh.clinic-referrals.photo', [$r->id, $i]))->all(),
            'acknowledged_by_name'     => $r->acknowledger?->name,
            'acknowledged_at'          => $r->acknowledged_at?->toIso8601String(),
            'acknowledgment_remarks'   => $r->acknowledgment_remarks,
            'acknowledged_pin_verified' => $r->acknowledged_pin_verified,
            'concurred_by_name'        => $r->concurrer?->name,
            'concurred_at'             => $r->concurred_at?->toIso8601String(),
            'concurrence_remarks'      => $r->concurrence_remarks,
            'concurred_pin_verified'   => $r->concurred_pin_verified,
        ];
    }
}
