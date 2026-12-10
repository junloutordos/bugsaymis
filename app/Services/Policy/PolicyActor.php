<?php

namespace App\Services\Policy;

use App\Services\HR\ActingAsService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\Request;

/** Agreement is personal: nobody can give it while viewing as, or acting for, someone else. */
class PolicyActor
{
    public function __construct(private ImpersonationService $impersonation) {}

    public function isSomeoneElse(Request $request): bool
    {
        return $this->impersonation->isActive($request)
            || $request->session()->has(ImpersonationService::KEY_STUDENT_IMPERSONATOR)
            || (bool) app(ActingAsService::class)->currentSubstitution($request);
    }
}
