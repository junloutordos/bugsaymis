<?php

namespace App\Http\Controllers\ResidenceHall;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResidenceHall\NightlyRecordRequest;
use App\Models\ResidenceHall\RhNightlyEvent;
use App\Models\ResidenceHall\RhNightlyHeadcountLine;
use App\Models\ResidenceHall\RhNightlyRecord;
use App\Models\ResidenceHall\RhNightlyReview;
use App\Services\ResidenceHall\NightlyMonitoringService as Nightly;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Mpdf\Mpdf;

/**
 * SWR-2026-0016 — Dorm Nightly Monitoring. Thin controller; the rules live in NightlyMonitoringService.
 * A hall the user may not see is a 404.
 */
class RhNightlyMonitoringController extends Controller
{
    public function __construct(private Nightly $service) {}

    // ── Board for one night ──────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user  = $request->user();
        $date  = $this->dateParam($request->query('date')) ?? $this->service->defaultNight();
        $halls = $this->service->halls($user);

        $reviews = RhNightlyReview::with(['records' => fn ($q) => $q->orderBy('id'), 'confirmer:id,name'])
            ->where('night_date', $date)->whereIn('residence_hall', $halls)->get()->keyBy('residence_hall');

        $board = collect($halls)->map(function (string $hall) use ($reviews, $user) {
            $review  = $reviews->get($hall);
            $records = $review?->records->keyBy('form_type') ?? collect();

            return [
                'hall'    => $hall,
                'label'   => $hall === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall',
                'summary' => $this->service->summarize($review),
                'review'  => $review ? [
                    'status'       => $review->status,
                    'confirmed_by' => $review->confirmer?->name,
                    'confirmed_at' => $review->confirmed_at?->toIso8601String(),
                    'remarks'      => $review->review_remarks,
                ] : null,
                'forms'   => collect(Nightly::FORMS)->map(function ($f, $type) use ($records, $user, $review) {
                    $r = $records->get($type);
                    $r?->setRelation('review', $review);

                    return [
                        'type'         => $type,
                        'label'        => $f['label'],
                        'time'         => Carbon::parse($f['time'])->format('g:i A'),
                        'record'       => $r ? [
                            'id'              => $r->id,
                            'submitted_at'    => $r->submitted_at->toIso8601String(),
                            'checked_by_name' => $r->checked_by_name,
                            'is_late'         => $r->is_late,
                            'present_count'   => $r->present_count,
                            'absent_count'    => $r->absent_count,
                            'photo_count'     => count($r->photo_keys ?? []),
                            'can_edit'        => $this->service->canEdit($user, $r),
                        ] : null,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        $reviewer = $user->isSuperAdmin() || $user->hasPermission('rh.nightly.review');

        return Inertia::render('ResidenceHall/Nightly/Index', [
            'date'      => $date,
            'isTonight' => $date === $this->service->defaultNight(),
            'board'     => $board,
            'fileNight' => $this->service->nightFor(now()),
            'needsReview' => $reviewer
                ? RhNightlyReview::whereIn('residence_hall', $halls)->where('status', RhNightlyReview::PENDING)
                    ->where('night_date', '<', now()->toDateString())->orderByDesc('night_date')->limit(10)->get()
                    ->map(fn ($r) => ['date' => $r->night_date->toDateString(), 'hall' => $r->residence_hall])->all()
                : [],
            'can'       => $this->can($user),
            'halls'     => $halls,
        ]);
    }

    // ── Forms ────────────────────────────────────────────────────────────────

    public function create(Request $request, string $type)
    {
        abort_unless(isset(Nightly::FORMS[$type]), 404);
        $user  = $request->user();
        $night = $this->service->nightFor(now());

        if (! $night) {
            return redirect()->route('rh.nightly.index')->with('error', 'Nightly forms open at 5:00 PM.');
        }

        $halls = $this->service->halls($user);
        $hall  = $user->rh_hall ?: (in_array($request->query('hall'), $halls, true) ? $request->query('hall') : null);

        if ($hall && ($existing = RhNightlyRecord::where('night_date', $night)->where('residence_hall', $hall)->where('form_type', $type)->first())) {
            return redirect()->route('rh.nightly.edit', $existing->id)
                ->with('error', Nightly::FORMS[$type]['label'] . ' was already submitted for tonight. You can correct it here.');
        }

        return Inertia::render('ResidenceHall/Nightly/Form', $this->formProps($user, $type, $night, $hall, null));
    }

    public function edit(Request $request, int $id)
    {
        $user   = $request->user();
        $record = RhNightlyRecord::with('review')->findOrFail($id);
        abort_unless($this->service->canAccessHall($user, $record->residence_hall), 404);

        if (! $this->service->canEdit($user, $record)) {
            return redirect()->route('rh.nightly.show', [$record->night_date->toDateString(), $record->residence_hall])
                ->with('error', 'This record can no longer be edited here. Add an addendum on the night page.');
        }

        return Inertia::render('ResidenceHall/Nightly/Form', $this->formProps(
            $user, $record->form_type, $record->night_date->toDateString(), $record->residence_hall, $record,
        ));
    }

    public function store(NightlyRecordRequest $request, string $type)
    {
        abort_unless(isset(Nightly::FORMS[$type]), 404);
        abort_unless($request->user()->hasPermission('rh.nightly.submit'), 403);

        $record = $this->service->submit($request->user(), $type, $request->payload());

        return redirect()->route('rh.nightly.index', ['date' => $record->night_date->toDateString()])
            ->with('success', Nightly::FORMS[$type]['label'] . ' submitted'
                . ($record->is_late ? ' (marked late).' : '.') . ' The SSD Chief is notified at 8:00 AM.');
    }

    public function update(NightlyRecordRequest $request, int $id)
    {
        $record = $this->service->update($request->user(), $id, $request->payload());

        return redirect()->route('rh.nightly.show', [$record->night_date->toDateString(), $record->residence_hall])
            ->with('success', 'Record updated.');
    }

    private function formProps($user, string $type, string $night, ?string $hall, ?RhNightlyRecord $record): array
    {
        $roster = ($type === RhNightlyRecord::HEADCOUNT && $hall) ? $this->service->roster($hall, $night) : [];
        $lines  = $record?->lines()->get()->keyBy('rh_intern_id');

        return [
            'type'      => $type,
            'label'     => Nightly::FORMS[$type]['label'],
            'time'      => Carbon::parse(Nightly::FORMS[$type]['time'])->format('g:i A'),
            'night'     => $night,
            'hall'      => $hall,
            'halls'     => $this->service->halls($user),
            'hallLocked' => (bool) $user->rh_hall,
            'roster'    => $record
                // Editing keeps the dormers that were counted, not today's roster.
                ? $lines->map(fn ($l) => [
                    'intern_id' => $l->rh_intern_id, 'name' => $l->student_name,
                    'grade' => $l->grade_section ? (int) preg_replace('/\D/', '', $l->grade_section) : null,
                    'room' => $l->room_number, 'leave' => null,
                ])->sortBy(fn ($r) => [$r['grade'] ?? 99, $r['name']])->values()->all()
                : $roster,
            'checkers'  => $hall ? $this->service->checkers($hall) : [],
            'record'    => $record ? [
                'id'              => $record->id,
                'checked_by_type' => $record->referrer_id ? 'referrer' : ($record->checked_by_user_id === $user->id ? 'self' : 'keep'),
                'referrer_id'     => $record->referrer_id,
                'checked_by_name' => $record->checked_by_name,
                'remarks'         => $record->remarks,
                'is_late'         => $record->is_late,
                'photos'          => collect($record->photo_keys ?? [])->keys()
                    ->map(fn ($i) => route('rh.nightly.photo', [$record->id, $i]))->all(),
                'lines'           => $lines->map(fn ($l) => [
                    'rh_intern_id' => $l->rh_intern_id, 'present' => $l->is_present, 'remarks' => $l->remarks,
                    'leave_pass_id' => $l->leave_pass_id,
                ])->values()->all(),
            ] : null,
            'clinic'    => $hall && $type !== RhNightlyRecord::HEADCOUNT ? $this->service->clinicReferrals($user, $hall, $night) : [],
            'canFileReferral' => $user->hasPermission('rh.clinic-referrals.submit'),
            'limits'    => ['photos' => Nightly::MAX_PHOTOS],
            'lateAfter' => Carbon::parse($night . ' ' . Nightly::FORMS[$type]['time'])->addMinutes(Nightly::LATE_AFTER_MINUTES)->toIso8601String(),
        ];
    }

    // ── Night page (review) ──────────────────────────────────────────────────

    public function show(Request $request, string $date, string $hall)
    {
        $user = $request->user();
        abort_unless(in_array($hall, Nightly::HALLS, true) && $this->service->canAccessHall($user, $hall), 404);

        $review = RhNightlyReview::with(['records.submitter:id,name', 'confirmer:id,name', 'events.user:id,name'])
            ->where('night_date', $date)->where('residence_hall', $hall)->first();

        if ($review) {
            $this->service->logView($review, $user);
        }

        $records = ($review?->records ?? collect())->keyBy('form_type');
        $auditor = $user->isSuperAdmin() || $user->hasAnyPermission(['rh.nightly.correct', 'rh.nightly.review']);

        $submittedHere = $review?->records->contains('submitted_by', $user->id) ?? false;
        $ended         = now()->gt(Carbon::parse($date, config('app.timezone'))->addDay()->startOfDay());

        return Inertia::render('ResidenceHall/Nightly/Show', [
            'date'    => $date,
            'hall'    => $hall,
            'hallLabel' => $hall === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall',
            'summary' => $this->service->summarize($review),
            'records' => collect(Nightly::FORMS)->map(function ($f, $type) use ($records, $user, $review) {
                $r = $records->get($type);
                if ($r) {
                    $r->setRelation('review', $review);
                }

                return [
                    'type'  => $type,
                    'label' => $f['label'],
                    'time'  => Carbon::parse($f['time'])->format('g:i A'),
                    'record' => $r ? [
                        'id'              => $r->id,
                        'submitted_at'    => $r->submitted_at->toIso8601String(),
                        'updated'         => $r->updated_at && $r->updated_at->gt($r->created_at->addMinute()),
                        'is_late'         => $r->is_late,
                        'checked_by_name' => $r->checked_by_name,
                        'submitted_by_name' => $r->submitter?->name,
                        'remarks'         => $r->remarks,
                        'photos'          => collect($r->photo_keys ?? [])->keys()
                            ->map(fn ($i) => route('rh.nightly.photo', [$r->id, $i]))->all(),
                        'present_count'   => $r->present_count,
                        'absent_count'    => $r->absent_count,
                        'lines'           => $type === RhNightlyRecord::HEADCOUNT
                            ? $r->lines()->orderByDesc('is_present')->get()->sortBy([['is_present', 'asc'], ['student_name', 'asc']])
                                ->map(fn (RhNightlyHeadcountLine $l) => [
                                    'name' => $l->student_name, 'grade' => $l->grade_section, 'room' => $l->room_number,
                                    'present' => $l->is_present, 'remarks' => $l->remarks,
                                ])->values()->all()
                            : [],
                        'can_edit'        => $this->service->canEdit($user, $r),
                    ] : null,
                ];
            })->values()->all(),
            'review'  => $review ? [
                'status'       => $review->status,
                'confirmed_by' => $review->confirmer?->name,
                'confirmed_at' => $review->confirmed_at?->toIso8601String(),
                'remarks'      => $review->review_remarks,
                'pin_verified' => $review->confirmed_pin_verified,
            ] : null,
            'events'  => ($review?->events ?? collect())
                ->reject(fn ($e) => in_array($e->action, ['viewed', 'exported'], true) && ! $auditor)
                ->map(fn ($e) => [
                    'id' => $e->id, 'action' => $e->action, 'note' => $e->note,
                    'user_name' => $e->user?->name, 'created_at' => $e->created_at?->toIso8601String(),
                ])->values()->all(),
            'hasPin'  => ! empty($user->signature_pin),
            'can'     => [
                ...$this->can($user),
                'confirm'  => ($user->isSuperAdmin() || $user->hasPermission('rh.nightly.review'))
                    && $ended && ! $submittedHere && ! ($review?->isConfirmed() ?? false),
                'confirmBlockedReason' => ! $ended ? 'The night is not over yet.' : ($submittedHere ? 'You filed one of these forms, so someone else must confirm.' : null),
                'addendum' => $this->service->canAddend($user, $hall),
                'fileNow'  => $this->service->nightFor(now()) === $date && $user->hasPermission('rh.nightly.submit'),
            ],
        ]);
    }

    public function confirm(Request $request, string $date, string $hall)
    {
        $this->assertNight($date, $hall);
        $data = $request->validate(['remarks' => ['nullable', 'string', 'max:2000'], 'pin' => ['nullable', 'string', 'max:10']]);
        $this->service->confirm($request->user(), $date, $hall, $data['remarks'] ?? null, $data['pin'] ?? null);

        return back()->with('success', 'Night confirmed.');
    }

    public function addendum(Request $request, string $date, string $hall)
    {
        $this->assertNight($date, $hall);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->service->addAddendum($request->user(), $date, $hall, $data['note']);

        return back()->with('success', 'Addendum added.');
    }

    /** Private S3 photo, streamed only to someone who may see that hall. */
    public function photo(Request $request, int $id, int $index)
    {
        $record = RhNightlyRecord::findOrFail($id);
        abort_unless($this->service->canAccessHall($request->user(), $record->residence_hall), 404);

        $key = ($record->photo_keys ?? [])[$index] ?? null;
        abort_unless($key && str_starts_with($key, "rh/nightly/{$record->id}/") && Storage::disk('s3')->exists($key), 404);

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

    public function pdf(Request $request, string $date, string $hall)
    {
        $this->assertNight($date, $hall);
        $user = $request->user();
        abort_unless($this->service->canAccessHall($user, $hall), 404);

        $review = RhNightlyReview::with(['records.lines', 'confirmer:id,name'])
            ->where('night_date', $date)->where('residence_hall', $hall)->firstOrFail();
        $this->service->log($review->id, null, $user, 'exported', 'Night PDF');

        $html = view('residence-hall.nightly-night', [
            'review' => $review, 'hall' => $hall, 'date' => Carbon::parse($date),
            'records' => $review->records->keyBy('form_type'), 'forms' => Nightly::FORMS,
        ])->render();

        return $this->pdfResponse($html, "Dorm-Nightly-{$hall}-{$date}.pdf", 'P');
    }

    public function register(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'month'  => ['required', 'date_format:Y-m'],
            'hall'   => ['required', Rule::in(Nightly::HALLS)],
            'format' => ['nullable', Rule::in(['pdf', 'csv'])],
        ]);
        abort_unless($this->service->canAccessHall($user, $data['hall']), 404);

        $start = Carbon::createFromFormat('Y-m', $data['month'], config('app.timezone'))->startOfMonth();
        $end   = $start->copy()->endOfMonth();

        $reviews = RhNightlyReview::with(['records.lines', 'confirmer:id,name'])
            ->where('residence_hall', $data['hall'])->whereBetween('night_date', [$start->toDateString(), $end->toDateString()])
            ->get()->keyBy(fn ($r) => $r->night_date->toDateString());

        foreach ($reviews as $review) {
            RhNightlyEvent::create([
                'rh_nightly_review_id' => $review->id, 'user_id' => $user->id, 'action' => 'exported',
                'note' => 'Monthly register ' . $data['month'], 'ip_address' => $request->ip(),
            ]);
        }

        $name = "Dorm-Nightly-Register-{$data['hall']}-{$data['month']}";

        if (($data['format'] ?? 'pdf') === 'csv') {
            return $this->csv($reviews, $start, $name . '.csv');
        }

        $html = view('residence-hall.nightly-register', [
            'reviews' => $reviews, 'month' => $start, 'days' => $start->daysInMonth, 'hall' => $data['hall'], 'forms' => Nightly::FORMS,
        ])->render();

        return $this->pdfResponse($html, $name . '.pdf', 'L');
    }

    private function pdfResponse(string $html, string $filename, string $orientation)
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => $orientation,
            'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 14,
            'default_font' => 'dejavusans', 'default_font_size' => 8,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle($filename);
        $mpdf->SetFooter('Dorm Nightly Monitoring|Page {PAGENO} of {nbpg}|Printed {DATE j M Y}');
        $mpdf->WriteHTML($html);

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    private function csv($reviews, Carbon $start, string $filename)
    {
        // Spreadsheet formula injection guard: free text never starts with = + - @ in a cell.
        $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;

        return response()->streamDownload(function () use ($reviews, $start, $safe) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Night', 'Hall', 'Form', 'Submitted at', 'Late', 'Checked / Monitored by', 'Present', 'Absent',
                'Remarks', 'Absent dormers (reason)', 'Photos', 'SSD Chief', 'SSD Chief confirmed at', 'SSD Chief remarks']);
            for ($d = 1; $d <= $start->daysInMonth; $d++) {
                $date   = $start->copy()->day($d)->toDateString();
                $review = $reviews->get($date);
                foreach (Nightly::FORMS as $type => $f) {
                    $r = $review?->records->firstWhere('form_type', $type);
                    fputcsv($out, array_map($safe, [
                        $date, $review?->residence_hall, $f['label'],
                        $r?->submitted_at->format('Y-m-d H:i'), $r ? ($r->is_late ? 'Yes' : 'No') : 'NOT SUBMITTED',
                        $r?->checked_by_name, $r?->present_count, $r?->absent_count, $r?->remarks,
                        $r ? $r->lines->where('is_present', false)->map(fn ($l) => $l->student_name . ' (' . $l->remarks . ')')->implode('; ') : null,
                        $r ? count($r->photo_keys ?? []) : null,
                        $review?->confirmer?->name, $review?->confirmed_at?->format('Y-m-d H:i'), $review?->review_remarks,
                    ]));
                }
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function dateParam($v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
    }

    private function assertNight(string $date, string $hall): void
    {
        abort_unless($this->dateParam($date) && in_array($hall, Nightly::HALLS, true), 404);
    }

    private function can($user): array
    {
        return [
            'submit'  => $user->hasPermission('rh.nightly.submit'),
            'correct' => $user->hasPermission('rh.nightly.correct'),
            'review'  => $user->hasPermission('rh.nightly.review'),
            'export'  => $user->hasPermission('rh.nightly.export'),
            'names'   => $user->hasPermission('rh.clinic-referrals.manage'),
        ];
    }
}
