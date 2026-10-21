<?php

namespace App\Http\Controllers\StudentAttendance\Api;

use App\Http\Controllers\Controller;
use App\Services\SCM\ScmReleasedGradesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GradeApiController extends Controller
{
    public function __construct(private ScmReleasedGradesService $releasedGrades)
    {
    }

    /**
     * GET /api/mobile/students/{studentId}/grades
     *
     * Returns the student's RELEASED grades (SCM packets locked and released by
     * the Registrar/CID/SSD) for the current or requested school year. Only accessible by a parent linked to this student.
     */
    public function show(Request $request, int $studentId): JsonResponse
    {
        $parentContact = $request->user();

        $linked = DB::table('student_parent_contact')
            ->where('parent_contact_id', $parentContact->id)
            ->where('student_id', $studentId)
            ->exists();

        if (! $linked) {
            return response()->json(['message' => 'Student not linked to your account.'], 403);
        }

        $student = DB::table('students')
            ->where('id', $studentId)
            ->first(['id', 'lastname', 'firstname']);

        return response()->json(
            $this->releasedGrades->payload($studentId, $request->integer('school_year_id') ?: null, $student)
        );
    }
}
