<?php

namespace App\Http\Controllers;

use App\Services\FacultyDashboardService;
use App\Services\PersonalDashboardService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request, PersonalDashboardService $dashboard, FacultyDashboardService $faculty)
    {
        $user = $request->user();

        return Inertia::render('Dashboard', [
            ...$dashboard->payload($user),
            'faculty' => $faculty->payload($user),
        ]);
    }

    /** Calendar events for the range FullCalendar is currently displaying. */
    public function calendarEvents(Request $request, PersonalDashboardService $dashboard): JsonResponse
    {
        $data = $request->validate([
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after:start'],
        ]);

        $start = Carbon::parse($data['start'])->startOfDay();
        // Month/week grids are at most ~6 weeks; cap so a crafted request can't scan everything.
        $end = Carbon::parse($data['end'])->min($start->copy()->addDays(62))->endOfDay();

        return response()->json($dashboard->calendarEvents($request->user(), $start, $end));
    }
}
