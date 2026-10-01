<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\SchoolYearQuarter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SchoolYearQuarterController extends Controller
{
    /** PUT /school-year-quarters — upsert one quarter's start/end for a school year. */
    public function upsert(Request $request): JsonResponse
    {
        abort_unless(Auth::user()->hasPermission('class-records.admin'), 403, 'Only administrators can configure the quarter calendar.');

        $validated = $request->validate([
            'school_year_id' => 'required|integer|exists:school_years,id',
            'quarter'        => 'required|integer|min:1|max:4',
            'start_date'     => 'nullable|date|required_without:end_date',
            'end_date'       => 'nullable|date|required_without:start_date|after_or_equal:start_date',
        ]);

        $row = SchoolYearQuarter::updateOrCreate(
            ['school_year_id' => $validated['school_year_id'], 'quarter' => $validated['quarter']],
            ['start_date' => $validated['start_date'] ?? null, 'end_date' => $validated['end_date'] ?? null],
        );

        return response()->json(['message' => "Quarter {$validated['quarter']} dates saved.", 'data' => $row]);
    }

    /** DELETE /school-year-quarters/{schoolYearQuarter} */
    public function destroy(SchoolYearQuarter $schoolYearQuarter): JsonResponse
    {
        abort_unless(Auth::user()->hasPermission('class-records.admin'), 403, 'Only administrators can configure the quarter calendar.');

        $schoolYearQuarter->delete();

        return response()->json(['message' => 'Quarter dates cleared.']);
    }
}
