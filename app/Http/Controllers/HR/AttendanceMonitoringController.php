<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Services\HR\AttendanceMonitoringService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

class AttendanceMonitoringController extends Controller
{
    public function __construct(private readonly AttendanceMonitoringService $monitoring)
    {
    }

    public function index(Request $request)
    {
        $this->authorize('hr.attendance.monitor');

        [$divisionId, $isCampusLens] = $this->resolveLens($request);

        $date = $request->filled('date') ? $request->string('date')->toString() : Carbon::today()->toDateString();

        $data = $this->monitoring->buildRoster($divisionId, $date);

        return Inertia::render('HR/AttendanceMonitoring/Index', array_merge($data, [
            'date' => $date,
            'lens' => [
                'campus'     => $isCampusLens,
                'divisionId' => $divisionId,
            ],
            'divisions' => $isCampusLens
                ? Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name'])
                : [],
            'canViewDtr' => $request->user()->hasAnyPermission(['hr.dtr.view', 'hr.dtr.manage']),
        ]));
    }

    /**
     * Administrator / OCD / HR: campus-wide, optionally filtered to one
     * division. A Division Chief is locked to their own division. Mirrors
     * ExecutiveDashboardController::resolveLens().
     *
     * @return array{0: ?int, 1: bool}
     */
    private function resolveLens(Request $request): array
    {
        return $this->monitoring->lens($request->user(), $request->integer('division_id') ?: null);
    }
}
