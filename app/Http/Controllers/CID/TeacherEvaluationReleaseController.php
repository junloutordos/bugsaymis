<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherEvaluationReleaseController extends Controller
{
    public function __construct(private ReleaseService $release) {}

    public function store(Request $request, Period $period): JsonResponse
    {
        $data = $request->validate([
            'all' => 'sometimes|boolean',
            'result_ids' => 'required_without:all|array|min:1',
            'result_ids.*' => 'integer',
            'pin' => 'required|string',
        ]);

        $ids = $request->boolean('all')
            ? Result::where('period_id', $period->id)->pluck('id')->all()
            : $data['result_ids'];

        try {
            return response()->json($this->release->release($period, $ids, $request->user(), $data['pin']));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
