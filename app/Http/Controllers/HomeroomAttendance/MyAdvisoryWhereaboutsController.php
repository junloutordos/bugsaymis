<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\HomeroomAttendance\StudentWhereaboutsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class MyAdvisoryWhereaboutsController extends Controller
{
    public function __construct(private RosterService $roster, private StudentWhereaboutsService $whereabouts) {}

    // ── GET /homeroom-attendance/my-advisory/whereabouts ────────────────────
    // Read-only, the adviser's OWN advisory section(s) only (same scope as My Advisory).

    public function index(Request $request)
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $sections = $this->roster->myAdvisorySections($user, $term->id, $sy->id);
        abort_if($sections->isEmpty(), 403, 'You have no advisory section assigned.');

        $date = $this->date($request->query('date'));

        $boards = $sections->map(fn ($section) => [
            'section' => ['id' => $section->id, 'name' => $section->sectionname, 'level' => $section->levelid],
            'students' => $this->whereabouts->forDay($this->roster->studentsForSection($section->id, $sy->id), $section->id, $sy->id, $date),
        ])->values();

        return Inertia::render('HomeroomAttendance/MyAdvisoryWhereabouts', [
            'boards' => $boards,
            'date' => $date,
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }

    /** Defaults to today; a future or unparsable date falls back to today. */
    private function date(?string $raw): string
    {
        try {
            $d = $raw ? Carbon::parse($raw) : now();
        } catch (\Throwable) {
            $d = now();
        }

        return ($d->isFuture() ? now() : $d)->toDateString();
    }
}
