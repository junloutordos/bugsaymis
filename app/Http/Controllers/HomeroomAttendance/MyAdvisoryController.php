<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\Section;
use App\Models\Student;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\Students\StudentProfilePresenter;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class MyAdvisoryController extends Controller
{
    public function __construct(private RosterService $roster) {}

    // ── GET /homeroom-attendance/my-advisory ────────────────────────────────
    // Read-only: the adviser's own advisory section(s) and student info only
    // — no write actions live on this page. See RosterService::
    // myAdvisorySections() for why this is scoped narrower than the rest of
    // the Homeroom Attendance module (adviser-only, no coordinator range).

    public function index()
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $sections = $this->roster->myAdvisorySections($user, $term->id, $sy->id);
        abort_if($sections->isEmpty(), 403, 'You have no advisory section assigned.');

        $roster = $sections->map(function (Section $section) use ($sy) {
            $students = $this->roster->studentsForSection($section->id, $sy->id);

            return [
                'section' => ['id' => $section->id, 'name' => $section->sectionname, 'level' => $section->levelid],
                'students' => $students->map(fn (Student $student) => StudentProfilePresenter::present($student))->values(),
            ];
        })->values();

        return Inertia::render('HomeroomAttendance/MyAdvisory', [
            'sections' => $sections->map(fn (Section $s) => ['id' => $s->id, 'name' => $s->sectionname, 'level' => $s->levelid])->values(),
            'roster' => $roster,
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }

}
