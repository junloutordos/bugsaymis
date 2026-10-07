<?php

namespace App\Http\Controllers\SoftwareRequests;

use App\Http\Controllers\Controller;
use App\Models\SoftwareRequest;
use App\Models\SoftwareRequestAttachment;
use App\Models\User;
use App\Services\SoftwareRequests\SoftwareRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SoftwareRequestController extends Controller
{
    public function __construct(private SoftwareRequestService $service) {}

    public function index(): Response
    {
        $this->assertEmployee();

        $requests = SoftwareRequest::where('user_id', Auth::id())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($r) => [
                'id'         => $r->id,
                'request_no' => $r->request_no,
                'type'       => $r->type,
                'title'      => $r->title,
                'status'     => $r->status,
                'created_at' => $r->created_at?->toIso8601String(),
            ]);

        return Inertia::render('SoftwareRequests/Index', ['requests' => $requests]);
    }

    public function create(): Response
    {
        $this->assertEmployee();

        return Inertia::render('SoftwareRequests/Create', [
            'modules' => $this->moduleOptions(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertEmployee();

        $data = $request->validate([
            'type'                   => 'required|in:' . implode(',', SoftwareRequest::TYPES),
            'title'                  => 'required|string|max:200',
            'description'            => 'required|string|min:20|max:8000',
            'module_key'             => 'nullable|string|max:100',
            'justification'          => 'nullable|string|max:4000',
            'urgency'                => 'nullable|in:' . implode(',', SoftwareRequest::URGENCIES),
            'affected_roles'         => 'nullable|string|max:1000',
            'attachments'            => 'nullable|array|max:' . SoftwareRequestService::MAX_ATTACHMENTS,
            'attachments.*.kind'     => 'required|in:flowchart,document',
            'attachments.*.name'     => 'required|string|max:255',
            'attachments.*.data_uri' => 'required|string',
        ]);

        $created = $this->service->create(Auth::user(), $data, $data['attachments'] ?? []);

        return response()->json([
            'request_no' => $created->request_no,
            'url'        => route('software-requests.show', $created),
        ]);
    }

    public function show(SoftwareRequest $softwareRequest): Response
    {
        $this->authorizeView($softwareRequest);

        return Inertia::render('SoftwareRequests/Show', [
            'request' => $this->service->mapRequest($softwareRequest, false),
        ]);
    }

    public function comment(Request $request, SoftwareRequest $softwareRequest): JsonResponse
    {
        $this->authorizeView($softwareRequest);

        $data = $request->validate(['body' => 'required|string|max:2000']);
        $this->service->addRequesterComment($softwareRequest, Auth::user(), $data['body']);

        return response()->json(['ok' => true]);
    }

    public function attachment(SoftwareRequest $softwareRequest, SoftwareRequestAttachment $attachment): StreamedResponse
    {
        $this->authorizeView($softwareRequest);
        abort_unless($attachment->software_request_id === $softwareRequest->id, 404);

        $stream = Storage::disk('s3')->readStream($attachment->s3_key);
        abort_if(! $stream, 404);

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type'        => $attachment->mime,
            'Content-Disposition' => 'inline; filename="' . addslashes($attachment->original_name) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'       => 'private, max-age=300',
        ]);
    }

    private function authorizeView(SoftwareRequest $r): void
    {
        $user = Auth::user();
        abort_unless($r->user_id === $user->id || $user->hasPermission('software-requests.manage') || $user->isSuperAdmin(), 403);
    }

    private function assertEmployee(): void
    {
        abort_unless(User::employees()->whereKey(Auth::id())->exists(), 403);
    }

    /** Existing modules the requester can point an enhancement/modification at. */
    private function moduleOptions(): array
    {
        return collect(config('software_requests.modules', []))
            ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])
            ->values()
            ->all();
    }
}
