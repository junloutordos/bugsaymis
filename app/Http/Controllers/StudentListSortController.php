<?php

namespace App\Http\Controllers;

use App\Support\StudentOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentListSortController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['mode' => ['required', 'in:'.StudentOrder::ALPHA.','.StudentOrder::SEX]]);

        $request->user()->forceFill(['student_list_sort' => $data['mode']])->save();

        return response()->json(['mode' => $data['mode']]);
    }
}
