<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Services\HR\NetworkTrustService;
use Illuminate\Http\Request;

/**
 * Students must evaluate from the campus network so a parent cannot do it for them.
 * The IP is read from REMOTE_ADDR — nginx has already replaced it with the real
 * client IP (CF-Connecting-IP) — never from X-Forwarded-For, which a client can forge.
 * With no network rules configured the gate stays open, like the other campus checks.
 */
class CampusAccess
{
    public function __construct(private NetworkTrustService $network) {}

    public function allows(Request $request, ?Period $period): bool
    {
        if (! $period || ! $period->campus_only) {
            return true;
        }

        $status = $this->network->resolve($request->server('REMOTE_ADDR'))['status'];

        return in_array($status, ['trusted', 'unconfigured'], true);
    }
}
