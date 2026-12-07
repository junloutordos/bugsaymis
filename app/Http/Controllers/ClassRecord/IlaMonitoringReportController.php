<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Services\ClassRecord\IlaMonitoringReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ILA Monitoring Report (SWR-2026-0073): the subject teacher's submission. The signers act from the Approvals Inbox. */
class IlaMonitoringReportController extends Controller
{
    public function __construct(private readonly IlaMonitoringReportService $reports) {}

    public function submit(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $data = $request->validate(['pin' => 'nullable|string|max:20']);

        $this->reports->submit($classRecord, $q, $request->user(), $data['pin'] ?? null);

        return response()->json([
            'message' => 'ILA Monitoring Report signed and sent to the Homeroom Coordinator.',
            'workflow' => $this->reports->workflowFor($classRecord->fresh(), $q, $request->user()),
        ]);
    }
}
