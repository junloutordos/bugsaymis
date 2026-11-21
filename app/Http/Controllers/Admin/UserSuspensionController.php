<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserSuspensionService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class UserSuspensionController extends Controller
{
    public function suspend(Request $request, User $user, UserSuspensionService $service)
    {
        $data = $request->validate([
            'reason' => 'required|string|max:1000',
            'until' => 'nullable|date|after:now',
        ]);

        $service->suspend($user, $request->user(), $data['reason'], ! empty($data['until']) ? Carbon::parse($data['until']) : null);

        $message = "{$user->name} has been suspended.";

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('success', $message);
    }

    public function unsuspend(Request $request, User $user, UserSuspensionService $service)
    {
        $service->unsuspend($user, $request->user());

        $message = "{$user->name} has been unsuspended.";

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('success', $message);
    }
}
