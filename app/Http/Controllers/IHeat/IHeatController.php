<?php

namespace App\Http\Controllers\IHeat;

use App\Http\Controllers\Controller;
use App\Services\IHeat\IHeatAccess;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

abstract class IHeatController extends Controller
{
    /** What the signed-in user can do; the shell uses it to show the right tabs. */
    protected function abilities(): array
    {
        $access = app(IHeatAccess::class);
        $user   = Auth::user();

        return ['self' => $access->canSelfAssess($user), 'review' => $access->canReview($user), 'manage' => $access->canManage($user)];
    }

    /** Runs a workflow action; refusals come back as plain-language messages (JSON 422, or the global error toast). */
    protected function respond(Request $request, \Closure $action, string $success)
    {
        try {
            $action();
        } catch (DomainException $e) {
            return $request->wantsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->withErrors(['_error' => $e->getMessage()]);
        }

        return $request->wantsJson() ? response()->json(['ok' => true, 'message' => $success]) : back()->with('success', $success);
    }
}
