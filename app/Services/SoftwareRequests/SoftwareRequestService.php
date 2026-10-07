<?php

namespace App\Services\SoftwareRequests;

use App\Jobs\SoftwareRequests\TriageSoftwareRequestJob;
use App\Models\SoftwareRequest;
use App\Models\SoftwareRequestAttachment;
use App\Models\SoftwareRequestEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SoftwareRequestService
{
    public const MAX_ATTACHMENT_BYTES = 4 * 1024 * 1024;
    public const MAX_ATTACHMENTS = 6;

    private const ALLOWED_MIMES = [
        'image/png'       => 'png',
        'image/jpeg'      => 'jpg',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    /** Events a requester may see on their own timeline (AI triage stays admin-only). */
    private const REQUESTER_VISIBLE_EVENTS = ['submitted', 'comment', 'needs_info', 'approved', 'declined', 'deferred', 'agent_status', 'released'];

    /**
     * @param  array<int, array{kind:string,name:string,data_uri:string}>  $attachments
     */
    public function create(User $user, array $data, array $attachments): SoftwareRequest
    {
        // Decode + verify everything first so a bad file never leaves a half-created request behind.
        $decoded = array_map(fn ($a) => $this->decodeAttachment($a['data_uri']) + ['kind' => $a['kind'], 'name' => $a['name']], $attachments);

        $request = DB::transaction(function () use ($user, $data) {
            return SoftwareRequest::create([
                'request_no'     => $this->generateNo(),
                'user_id'        => $user->id,
                'type'           => $data['type'],
                'title'          => $data['title'],
                'description'    => $data['description'],
                'module_key'     => $data['module_key'] ?? null,
                'justification'  => $data['justification'] ?? null,
                'urgency'        => $data['urgency'] ?? 'normal',
                'affected_roles' => $data['affected_roles'] ?? null,
            ]);
        });

        foreach ($decoded as $file) {
            $this->storeDecoded($request, $file);
        }

        $this->addEvent($request, 'submitted', null, $user->id);

        TriageSoftwareRequestJob::dispatch($request->id)->afterCommit();

        return $request;
    }

    public function generateNo(): string
    {
        $prefix = 'SWR-' . now()->format('Y');

        $seq = SoftwareRequest::where('request_no', 'like', "{$prefix}-%")
            ->lockForUpdate()
            ->select(DB::raw("MAX(CAST(SUBSTRING_INDEX(request_no, '-', -1) AS UNSIGNED)) as seq"))
            ->value('seq') ?? 0;

        return sprintf('%s-%04d', $prefix, $seq + 1);
    }

    /** @return array{mime:string,bytes:string} */
    public function decodeAttachment(string $dataUri): array
    {
        if (! preg_match('#^data:([a-z]+/[a-z+.-]+);base64,(.+)$#s', $dataUri, $m) || ! isset(self::ALLOWED_MIMES[$m[1]])) {
            throw ValidationException::withMessages(['attachments' => 'Attachments must be PNG, JPEG, WebP or PDF files.']);
        }

        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['attachments' => 'An attachment could not be read.']);
        }
        if (strlen($bytes) > self::MAX_ATTACHMENT_BYTES) {
            throw ValidationException::withMessages(['attachments' => 'Each attachment must be 4 MB or smaller.']);
        }

        $actual = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($actual !== $m[1]) {
            throw ValidationException::withMessages(['attachments' => 'An attachment does not match its declared file type.']);
        }

        return ['mime' => $m[1], 'bytes' => $bytes];
    }

    public function storeAttachment(SoftwareRequest $request, string $kind, string $name, string $dataUri): SoftwareRequestAttachment
    {
        return $this->storeDecoded($request, $this->decodeAttachment($dataUri) + ['kind' => $kind, 'name' => $name]);
    }

    private function storeDecoded(SoftwareRequest $request, array $file): SoftwareRequestAttachment
    {
        $ext = self::ALLOWED_MIMES[$file['mime']];
        $key = sprintf('software-requests/%s/%d/%s.%s', now()->format('Y/m'), $request->id, bin2hex(random_bytes(8)), $ext);
        Storage::disk('s3')->put($key, $file['bytes']);

        return $request->attachments()->create([
            'kind'          => in_array($file['kind'], ['flowchart', 'document'], true) ? $file['kind'] : 'document',
            'original_name' => mb_substr(basename($file['name']), 0, 255),
            'mime'          => $file['mime'],
            'size'          => strlen($file['bytes']),
            's3_key'        => $key,
        ]);
    }

    public function addEvent(SoftwareRequest $request, string $type, ?string $body = null, ?int $userId = null, ?array $meta = null): SoftwareRequestEvent
    {
        return $request->events()->create(['type' => $type, 'body' => $body, 'user_id' => $userId, 'meta' => $meta]);
    }

    public function mapRequest(SoftwareRequest $r, bool $forAdmin = false): array
    {
        $r->loadMissing(['reporter', 'attachments', 'events.actor']);

        $events = $r->events
            ->when(! $forAdmin, fn ($c) => $c->filter(fn ($e) => in_array($e->type, self::REQUESTER_VISIBLE_EVENTS, true)))
            ->map(fn ($e) => [
                'id'         => $e->id,
                'type'       => $e->type,
                'body'       => $e->body,
                'actor'      => $e->user_id ? ($e->actor?->name ?? 'User') : 'System',
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all();

        $out = [
            'id'            => $r->id,
            'request_no'    => $r->request_no,
            'type'          => $r->type,
            'title'         => $r->title,
            'description'   => $r->description,
            'module_key'    => $r->module_key,
            'justification' => $r->justification,
            'urgency'       => $r->urgency,
            'affected_roles' => $r->affected_roles,
            'status'        => $r->status,
            'decision_note' => $r->decision_note,
            'created_at'    => $r->created_at?->toIso8601String(),
            'reporter'      => ['name' => $r->reporter?->name],
            'attachments'   => $r->attachments->map(fn ($a) => [
                'id'    => $a->id,
                'kind'  => $a->kind,
                'name'  => $a->original_name,
                'mime'  => $a->mime,
                'size'  => $a->size,
                'url'   => route('software-requests.attachments.show', [$r, $a]),
            ])->values()->all(),
            'events'        => $events,
        ];

        if ($forAdmin) {
            $out += [
                'triage_status' => $r->triage_status,
                'triage'        => $r->triage,
                'triage_error'  => $r->triage_error,
                'plan_md'       => $r->plan_md,
                'agent_note'    => $r->agent_note,
            ];
        }

        return $out;
    }
}
