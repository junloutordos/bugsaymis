<?php

namespace App\Http\Controllers\Planning;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\Planning\CalendarActivity;
use App\Models\SchoolCalendarEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** The Calendar of Activities everyone (employees) can see. Budget keys come only from CalendarActivity::forUser(). */
class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        abort_unless(User::employees()->whereKey($user->id)->exists(), 403);

        $syId = $request->integer('school_year_id') ?: SchoolYear::where('is_current', true)->value('id');

        $activities = CalendarActivity::with(['dates', 'proponent:id,name', 'office:id,name'])
            ->where(fn ($q) => $q->where('school_year_id', $syId)->orWhereNull('school_year_id'))
            ->get()
            ->sortBy(fn ($a) => $a->dates->first()?->date?->format('Y-m-d') ?? '9999')
            ->values()
            ->map(fn (CalendarActivity $a) => $a->forUser($user) + [
                'proponent_name' => $a->proponent?->name,
                'office_name'    => $a->office?->name,
            ]);

        return Inertia::render('Planning/Calendar/Index', [
            'activities'   => $activities,
            'holidays'     => SchoolCalendarEvent::whereBetween('date', [now()->subMonths(6)->toDateString(), now()->addMonths(18)->toDateString()])
                ->orderBy('date')->get(['date', 'event_type', 'grade_level', 'title']),
            'schoolYears'  => SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']),
            'schoolYearId' => $syId,
            'offices'      => Office::orderBy('name')->get(['id', 'name']),
            'pendingRequests' => \App\Models\Planning\CalendarDateChangeRequest::whereIn('status', \App\Models\Planning\CalendarDateChangeRequest::OPEN)
                ->where('holder_id', $user->id)->count(),
            'abilities'    => [
                'manage' => $user->hasPermission('planning.calendar.manage') && $user->hasPermission('planning.calendar.budget'),
                'budget' => $user->hasPermission('planning.calendar.budget'),
            ],
        ]);
    }
}
