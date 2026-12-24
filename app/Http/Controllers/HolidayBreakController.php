<?php

namespace App\Http\Controllers;

use App\Services\HolidayBreak;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class HolidayBreakController extends Controller
{
    public function __construct(private HolidayBreak $break) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $student = $request->routeIs('student-portal.*');

        if (! $this->break->active()) {
            return redirect()->route($student ? 'student-portal.dashboard' : 'dashboard');
        }

        $user = $request->user();
        $name = $student
            ? trim(Str::after((string) $request->session()->get('student_name'), ','))
            : (trim((string) $user->nickname) ?: app(\App\Services\PersonNameFormatter::class)->givenName($user));

        return Inertia::render('Holiday/Greeting', [
            'portal' => $student ? 'student' : 'staff',
            'name' => (string) $name,
            'message' => $this->break->message(),
            'endsAt' => $this->break->endsAt()->toIso8601String(),
            'canSkip' => ! $student && $this->break->canSkip($user),
        ]);
    }

    public function continue(Request $request): RedirectResponse
    {
        abort_unless($this->break->canSkip($request->user()), 403);

        $request->session()->put(HolidayBreak::SESSION_CONTINUED, true);

        return redirect()->to($request->session()->pull(HolidayBreak::SESSION_INTENDED, route('dashboard')));
    }
}
