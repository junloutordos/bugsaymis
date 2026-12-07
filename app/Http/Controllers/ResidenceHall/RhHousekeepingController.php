<?php

namespace App\Http\Controllers\ResidenceHall;

use App\Http\Controllers\Controller;
use App\Models\ResidenceHall\RhHousekeepingBatch;
use App\Models\ResidenceHall\RhHousekeepingCheck;
use App\Models\ResidenceHall\RhHousekeepingConforme;
use App\Services\DigitalSignatureService;
use App\Services\ResidenceHall\HousekeepingChecklistService as Checklist;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Mpdf\Mpdf;

/** Online Good Housekeeping Checklist (SWR-2026-0057, form PSHS-00-F-RHU-05). */
class RhHousekeepingController extends Controller
{
    public function __construct(private readonly Checklist $service, private readonly DigitalSignatureService $signatures) {}

    /** Hall and date the page opens on; a hall outside the user's scope is a 404. */
    private function resolve(Request $request): array
    {
        $halls = $this->service->halls($request->user());
        abort_if(! $halls, 403);

        $hall = $request->input('hall', $halls[0]);
        abort_unless(in_array($hall, $halls, true), 404);

        $date = $request->input('date', $this->service->defaultDate());
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) && Carbon::hasFormat($date, 'Y-m-d'), 404);

        return [$hall, $date, $halls];
    }

    // ── Entry (Dorm Assistant) ────────────────────────────────────────────────

    public function index(Request $request)
    {
        [$hall, $date, $halls] = $this->resolve($request);
        $user = $request->user();

        $batch  = RhHousekeepingBatch::with('reviewer:id,name')->where('residence_hall', $hall)->where('batch_date', $date)->first();
        $checks = $batch ? RhHousekeepingCheck::where('batch_id', $batch->id)->get()->keyBy('rh_room_id') : collect();

        $rooms = $this->service->rooms($hall)->map(function ($room) use ($checks) {
            $c = $checks->get($room->id);

            return [
                'id' => $room->id, 'room_number' => $room->room_number,
                'check' => $c ? [
                    'scores' => $c->scores, 'total' => (float) $c->total_score, 'average' => (float) $c->average_score,
                    'passed' => (bool) $c->passed, 'returned' => (bool) $c->is_returned, 'return_remarks' => $c->return_remarks,
                ] : null,
            ];
        })->values();

        return Inertia::render('ResidenceHall/Housekeeping/Index', [
            'hall'       => $hall,
            'halls'      => $halls,
            'date'       => $date,
            'isWorkday'  => $this->service->isWorkday($date),
            'items'      => Checklist::ITEMS,
            'rooms'      => $rooms,
            'inspectors' => $this->service->inspectors($hall),
            'batch'      => $batch ? [
                'status' => $batch->status, 'cycle' => $batch->cycle, 'is_late' => $batch->is_late,
                'inspected_by' => $batch->inspected_by_name, 'submitted_at' => $batch->submitted_at?->toIso8601String(),
                'reviewed_by' => $batch->reviewer?->name, 'reviewed_at' => $batch->reviewed_at?->toIso8601String(),
                'review_remarks' => $batch->review_remarks,
            ] : ['status' => 'draft', 'cycle' => 1],
            'can'        => [
                'submit' => $this->service->canSubmit($user),
                'review' => $this->service->canReview($user),
                'export' => $this->service->canExport($user),
            ],
            'hasPin'     => ! empty($user->signature_pin),
            'window'     => [Checklist::WINDOW_START, Checklist::WINDOW_END],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'hall'    => ['required', Rule::in(Checklist::HALLS)],
            'date'    => ['required', 'date_format:Y-m-d'],
            'room_id' => ['required', 'integer'],
            'scores'  => ['required', 'array'],
        ]);

        $this->service->saveRoom($request->user(), $data['hall'], $data['date'], (int) $data['room_id'], $data['scores']);

        return back()->with('success', 'Room saved.');
    }

    public function submit(Request $request)
    {
        $data = $request->validate([
            'hall'         => ['required', Rule::in(Checklist::HALLS)],
            'date'         => ['required', 'date_format:Y-m-d'],
            'inspector_id' => ['required', 'integer'],
            'pin'          => ['nullable', 'string', 'max:10'],
        ]);

        $batch = $this->service->submit($request->user(), $data['hall'], $data['date'], (int) $data['inspector_id'], $data['pin'] ?? null);

        return back()->with('success', 'Submitted to the SSD Chief' . ($batch->is_late ? ' (marked late).' : '.'));
    }

    // ── Review (SSD Chief) ────────────────────────────────────────────────────

    public function review(Request $request)
    {
        abort_unless($this->service->canReview($request->user()) || $request->user()->isSuperAdmin(), 403);
        [$hall, $date, $halls] = $this->resolve($request);

        $batches = RhHousekeepingBatch::whereIn('residence_hall', $halls)
            ->where('status', RhHousekeepingBatch::SUBMITTED)->orderBy('batch_date')->get()
            ->map(fn ($b) => ['id' => $b->id, 'hall' => $b->residence_hall, 'date' => $b->batch_date->toDateString(), 'submitted_at' => $b->submitted_at?->toIso8601String()]);

        $batch = RhHousekeepingBatch::with(['submitter:id,name', 'reviewer:id,name'])->where('residence_hall', $hall)->where('batch_date', $date)->first();
        $rooms = [];
        if ($batch && $batch->status !== RhHousekeepingBatch::DRAFT) {
            $checks = RhHousekeepingCheck::with('room:id,room_number')->where('batch_id', $batch->id)->get()
                ->sortBy(fn ($c) => (int) $c->room?->room_number)->values();
            $rooms = $checks->map(fn ($c) => [
                'id' => $c->rh_room_id, 'room_number' => $c->room?->room_number, 'scores' => $c->scores,
                'total' => (float) $c->total_score, 'average' => (float) $c->average_score, 'passed' => (bool) $c->passed,
                'returned' => (bool) $c->is_returned, 'return_remarks' => $c->return_remarks,
            ])->all();
        }

        return Inertia::render('ResidenceHall/Housekeeping/Review', [
            'hall' => $hall, 'halls' => $halls, 'date' => $date, 'items' => Checklist::ITEMS,
            'pending' => $batches,
            'batch' => $batch && $batch->status !== RhHousekeepingBatch::DRAFT ? [
                'id' => $batch->id, 'status' => $batch->status, 'cycle' => $batch->cycle, 'is_late' => $batch->is_late,
                'inspected_by' => $batch->inspected_by_name, 'submitted_by' => $batch->submitter?->name,
                'submitted_at' => $batch->submitted_at?->toIso8601String(), 'reviewed_by' => $batch->reviewer?->name,
                'reviewed_at' => $batch->reviewed_at?->toIso8601String(), 'review_remarks' => $batch->review_remarks,
                'own' => $batch->submitted_by === $request->user()->id,
            ] : null,
            'rooms'  => $rooms,
            'hasPin' => ! empty($request->user()->signature_pin),
            'signatureUri' => $this->signatures->getSignatureDataUri($request->user()),
        ]);
    }

    public function conform(Request $request, int $batchId)
    {
        $data = $request->validate(['remarks' => ['nullable', 'string', 'max:2000'], 'pin' => ['nullable', 'string', 'max:10']]);
        $this->service->conform($request->user(), $batchId, $data['remarks'] ?? null, $data['pin'] ?? null);

        return back()->with('success', 'Batch conformed.');
    }

    public function returnRooms(Request $request, int $batchId)
    {
        $data = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
            'rooms'   => ['required', 'array', 'min:1'],
            'rooms.*' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->service->returnRooms($request->user(), $batchId, $data['rooms'], $data['remarks'] ?? null);

        return back()->with('success', 'Returned to the Dorm Assistant.');
    }

    // ── Weekly summary and print ──────────────────────────────────────────────

    public function weekly(Request $request)
    {
        [$hall, $date, $halls] = $this->resolve($request);
        abort_unless($this->service->canSubmit($request->user()) || $this->service->canReview($request->user())
            || $request->user()->hasPermission('rh.housekeeping.view') || $this->service->canExport($request->user()), 403);

        return Inertia::render('ResidenceHall/Housekeeping/Weekly', [
            'hall' => $hall, 'halls' => $halls, 'date' => $date, 'items' => Checklist::ITEMS,
            'week' => $this->service->weekly($hall, $date),
            'canExport' => $this->service->canExport($request->user()),
        ]);
    }

    public function pdf(Request $request)
    {
        abort_unless($this->service->canExport($request->user()), 403);
        [$hall, $date] = $this->resolve($request);

        $week = $this->service->weekly($hall, $date, true);
        $html = view('residence-hall.housekeeping-weekly', ['week' => $week, 'items' => Checklist::ITEMS, 'hall' => $hall])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'L',
            'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 12,
            'default_font' => 'dejavusans', 'default_font_size' => 8,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $name = "Good-Housekeeping-{$hall}-{$week['week_start']}.pdf";
        $mpdf->SetTitle($name);
        $mpdf->SetFooter('PSHS-00-F-RHU-05-Ver02-Rev0|Page {PAGENO} of {nbpg}|Printed {DATE j M Y}');
        $mpdf->WriteHTML($html);

        return response($mpdf->Output($name, 'S'), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . $name . '"', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Legacy dormer conforme (superseded by the SSD Chief's conforme). Kept so old links do not break. */
    public function conforme(Request $request, RhHousekeepingCheck $rhHousekeepingCheck)
    {
        abort_unless($request->user()->hasPermission('rh.housekeeping.manage'), 403);
        $data = $request->validate(['rh_intern_id' => 'required|exists:rh_interns,id']);

        RhHousekeepingConforme::updateOrCreate(
            ['rh_housekeeping_check_id' => $rhHousekeepingCheck->id, 'rh_intern_id' => $data['rh_intern_id']],
            ['conforme_at' => now()]
        );

        return back()->with('success', 'Conforme recorded.');
    }
}
