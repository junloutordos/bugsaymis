<?php

namespace App\Http\Controllers;

use App\Services\Mfa\MfaPolicy;
use Inertia\Inertia;
use Inertia\Response;

class MfaGuideController extends Controller
{
    /** Plain-language setup guide. Readable by anyone signed in, including people still pending MFA. */
    public function show(MfaPolicy $policy): Response
    {
        return Inertia::render('Mfa/Guide', [
            'enforceAt' => $policy->enforceAt()?->toIso8601String(),
            'state' => $policy->state(),
            'trustDays' => (int) config('mfa.trust_days'),
            'videoUrl' => config('mfa.video_url'),
            'passkeysEnabled' => (bool) config('mfa.passkeys.enabled'),
        ]);
    }
}
