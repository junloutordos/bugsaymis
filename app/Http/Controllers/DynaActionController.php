<?php

namespace App\Http\Controllers;

use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Confirm or cancel an action Dyna prepared. Owner-only; all rules live in DynaActionService. */
class DynaActionController extends Controller
{
    public function __construct(private readonly DynaActionService $actions) {}

    public function confirm(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['via' => ['required', Rule::in(['tap', 'voice'])]]);

        try {
            return response()->json($this->actions->confirm($request->user(), $id, $data['via']));
        } catch (DynaActionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return response()->json($this->actions->cancel($request->user(), $id));
    }
}
