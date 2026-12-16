<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Services\HR\LeaveMonitorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Who is on leave and which recalls are open: campus-wide for the Director, per division for each chief. */
class LeaveMonitorController extends Controller
{
    public function __construct(private LeaveMonitorService $monitor) {}

    public function index(Request $request)
    {
        try {
            $props = $this->monitor->forUser($request->user(), $request->only(['division_id', 'leave_type_id', 'q', 'from']));
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        return Inertia::render('HR/Leave/Monitor', $props);
    }
}
