<?php

namespace App\Http\Controllers\Delegation;

use App\Http\Controllers\Controller;
use App\Models\DelegationRequest;
use App\Services\Delegation\SpecialOrderEvidence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SpecialOrderFileController extends Controller
{
    public function __construct(private SpecialOrderEvidence $evidence) {}

    /** GET /delegation/requests/{delegationRequest}/so — the uploaded scan, through the app (the bucket is private). */
    public function show(Request $request, DelegationRequest $delegationRequest)
    {
        abort_unless($this->evidence->canView($request->user(), $delegationRequest), 403);
        abort_unless($delegationRequest->so_file_path && Storage::disk('s3')->exists($delegationRequest->so_file_path), 404);

        return response(Storage::disk('s3')->get($delegationRequest->so_file_path), 200, [
            'Content-Type'           => $delegationRequest->so_file_mime,
            'Content-Disposition'    => 'inline; filename="'.addslashes($delegationRequest->so_file_name ?: 'special-order').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }

    /** GET /delegation/so/issuances?q= — released Special Orders to tag. */
    public function issuances(Request $request): JsonResponse
    {
        return response()->json(['issuances' => $this->evidence->issuanceChoices((string) $request->query('q', ''))]);
    }
}
