<?php

namespace App\Http\Middleware;

use App\Services\IPCRV2\IpcrV2StudentEvalService;
use Closure;
use Illuminate\Http\Request;

/** A page showing many IPCR rows looks student evaluation results up once per term, not once per mention. */
class RemembersStudentEvaluations
{
    public function handle(Request $request, Closure $next): mixed
    {
        // Reads only: anything that writes must see results as they are.
        return $request->isMethod('GET')
            ? IpcrV2StudentEvalService::remembering(fn () => $next($request))
            : $next($request);
    }
}
