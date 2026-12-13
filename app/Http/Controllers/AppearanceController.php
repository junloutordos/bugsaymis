<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AppearanceController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isEmployeeAccount(), 403);

        $data = $request->validate(['mode' => ['required', Rule::in(config('appearance.modes'))]]);
        $user->forceFill(['appearance' => $data['mode']])->save();

        return response()->json(['mode' => $data['mode']]);
    }
}
