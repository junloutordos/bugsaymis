<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MfaSetupController extends Controller
{
    public function __construct(private MfaPolicy $policy) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasMfaEnabled()) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Auth/MfaSetup', [
            'forced' => $this->policy->mustEnroll($user),
            'enforceAt' => $this->policy->enforceAt()?->toIso8601String(),
        ]);
    }
}
