<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\WatReschedule;
use App\Services\ClassRecord\WatRescheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Reschedule requests for plotted WAT assessments. Rules and notifications live in WatRescheduleService. */
class WatRescheduleController extends Controller
{
    public function __construct(private readonly WatRescheduleService $reschedules) {}

    /** GET — runs the same checks as a real request and reports what would happen, without writing anything. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'assessment_id' => 'required|integer|exists:class_record_assessments,id',
            'from_date' => 'required|date',
            'to_date' => 'required|date',
        ]);
        $assessment = ClassRecordAssessment::findOrFail($data['assessment_id']);

        $this->reschedules->validate($assessment, $data['from_date'], $data['to_date'], $request->user());

        return response()->json($this->reschedules->impact($assessment, $data['from_date'], $data['to_date']));
    }

    /** POST — the teacher files the request; the date does not change until the coordinator accepts. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'assessment_id' => 'required|integer|exists:class_record_assessments,id',
            'from_date' => 'required|date',
            'to_date' => 'required|date',
            'reason_code' => 'required|string|max:32',
            'reason_note' => 'nullable|string|max:500',
        ]);

        $reschedule = $this->reschedules->request(
            ClassRecordAssessment::findOrFail($data['assessment_id']),
            $data['from_date'], $data['to_date'], $data['reason_code'], $data['reason_note'] ?? null, $request->user(),
        );

        return response()->json(['id' => $reschedule->id, 'status' => $reschedule->status], 201);
    }

    public function accept(Request $request, WatReschedule $reschedule)
    {
        $this->reschedules->accept($reschedule, $request->user());

        return back()->with('success', 'Reschedule accepted. The assessment moved to '.$reschedule->to_date->format('F j').'; the teacher was notified.');
    }

    public function reject(Request $request, WatReschedule $reschedule)
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $this->reschedules->reject($reschedule, $request->user(), $data['reason']);

        return back()->with('success', 'Reschedule declined. The teacher and the students were notified.');
    }

    public function cancel(Request $request, WatReschedule $reschedule)
    {
        $this->reschedules->cancel($reschedule, $request->user());

        return back()->with('success', 'Reschedule request withdrawn.');
    }
}
