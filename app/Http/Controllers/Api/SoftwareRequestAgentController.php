<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SoftwareRequest;
use App\Models\SoftwareRequestAttachment;
use App\Services\SoftwareRequests\SoftwareRequestService;
use App\Services\SoftwareRequests\SpecExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SoftwareRequestAgentController extends Controller
{
    private const PICKUP_STATUSES = ['approved', 'in_development'];

    public function __construct(private SoftwareRequestService $service, private SpecExporter $spec) {}

    public function queue(): JsonResponse
    {
        $rows = SoftwareRequest::whereIn('status', self::PICKUP_STATUSES)
            ->orderBy('decided_at')
            ->get(['request_no', 'title', 'type', 'urgency', 'status', 'decided_at'])
            ->map(fn ($r) => [
                'request_no' => $r->request_no, 'title' => $r->title, 'type' => $r->type,
                'urgency' => $r->urgency, 'status' => $r->status, 'approved_at' => $r->decided_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function show(string $requestNo): JsonResponse
    {
        $r = $this->pickup($requestNo);

        return response()->json([
            'request_no'  => $r->request_no,
            'status'      => $r->status,
            'spec'        => $this->spec->markdown($r),
            'attachments' => $r->attachments->map(fn ($a) => [
                'id' => $a->id, 'kind' => $a->kind, 'name' => $a->original_name, 'mime' => $a->mime, 'size' => $a->size,
                'path' => "/api/software-requests-agent/{$r->request_no}/attachments/{$a->id}",
            ])->values(),
        ]);
    }

    public function attachment(string $requestNo, SoftwareRequestAttachment $attachment): StreamedResponse
    {
        $r = $this->pickup($requestNo);
        abort_unless($attachment->software_request_id === $r->id, 404);

        $stream = Storage::disk('s3')->readStream($attachment->s3_key);
        abort_if(! $stream, 404);

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, ['Content-Type' => $attachment->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    public function status(Request $request, string $requestNo): JsonResponse
    {
        // Not limited to pickup statuses so a stale move gets the explicit transition error, not a 404.
        $r = SoftwareRequest::where('request_no', $requestNo)->firstOrFail();
        $data = $request->validate([
            'status' => 'required|in:in_development,released',
            'note'   => 'nullable|string|max:2000',
        ]);

        try {
            $r = $this->service->agentTransition($r, $data['status'], $data['note'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => $r->status]);
    }

    private function pickup(string $requestNo): SoftwareRequest
    {
        return SoftwareRequest::with('attachments')
            ->where('request_no', $requestNo)
            ->whereIn('status', self::PICKUP_STATUSES)
            ->firstOrFail();
    }
}
