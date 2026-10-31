<?php

namespace App\Http\Controllers\PerformanceManagement;

use App\Http\Controllers\Controller;
use App\Http\Traits\SignsDocuments;
use App\Jobs\ProcessIssuanceRelease;
use App\Models\Committee;
use App\Models\Issuance;
use App\Models\IssuanceType;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Committee\CommitteeAccess;
use App\Services\DigitalSignatureService;
use App\Services\IssuanceService;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Issuances issued BY a committee (advisory, memo, notice, circular, or committee-defined types).
 *
 * Release path depends on the issuance type's committee_mode (set by OCD on campus-wide types; committee-owned types
 * default to OCD approval):
 *   direct -> the chair (or co-chair) signs and releases immediately;
 *   ocd    -> the chair signs and submits; OCD approves (and countersigns) or returns it with a reason.
 * Secretaries and other drafters can prepare drafts but never sign.
 */
class CommitteeIssuanceController extends Controller
{
    use SignsDocuments;

    public function __construct(
        private readonly IssuanceService $svc,
        private readonly CommitteeAccess $access,
        private readonly DigitalSignatureService $sigService,
    ) {}

    public function create(Request $request, Committee $committee): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->access->canDraftIssuance($user, $committee), 403);

        if (empty($committee->issuance_code)) {
            return redirect()->route('pm-committees.show', ['committee' => $committee->id, 'tab' => 'issuances'])
                ->withErrors(['issuance_code' => 'Set the committee issuance code first (it prefixes every control number).']);
        }

        $types = IssuanceType::availableForCommittee($committee->id);
        if ($types->isEmpty()) {
            return redirect()->route('pm-committees.show', ['committee' => $committee->id, 'tab' => 'issuances'])
                ->withErrors(['type' => 'No issuance types are available to this committee yet. Add one or ask OCD to open a campus-wide type.']);
        }

        return Inertia::render('Issuances/Create', array_merge([
            'typeLabels'   => $types->pluck('label', 'code')->all(),
            'typeModes'    => $types->mapWithKeys(fn ($t) => [$t->code => $t->committee_mode ?? 'ocd'])->all(),
            'committee'    => ['id' => $committee->id, 'name' => $committee->name, 'issuance_code' => $committee->issuance_code],
            'canSign'      => $this->access->canSignIssuance($user, $committee),
            'offices'      => \App\Models\Office::orderBy('name')->get(['id', 'name']),
            'divisions'    => \App\Models\Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name', 'acronym']),
            'users'        => User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'office_id', 'position']),
            'hasPin'       => ! empty($user->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($user),
        ], $this->svc->recipientTargetingOptions()));
    }

    public function store(Request $request, Committee $committee): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->access->canDraftIssuance($user, $committee), 403);
        abort_if(empty($committee->issuance_code), 422, 'Set the committee issuance code first.');

        $available = IssuanceType::availableForCommittee($committee->id)->pluck('code')->all();

        $validated = $request->validate(array_merge([
            'type'          => ['required', Rule::in($available)],
            'title'         => 'required|string|max:500',
            'content'       => 'nullable|string',
            'scan_base64'   => 'nullable|string',
            'scan_filename' => 'nullable|string|max:255',
            'scan_mime'     => 'required_with:scan_base64|nullable|string|in:application/pdf,image/jpeg,image/png',
            'should_release' => 'nullable|boolean',
            'pin'           => 'nullable|string',
        ], $this->svc->recipientTargetingRules()));

        $this->svc->assertHasRecipientSelection($validated);

        $wantsFinal = (bool) ($validated['should_release'] ?? false);
        if ($wantsFinal) {
            abort_unless($this->access->canSignIssuance($user, $committee), 403, 'Only the committee chair or co-chair can sign and release.');
            $this->assertPin($user, $validated['pin'] ?? null);
        }

        $year = now()->year;
        $month = now()->month;
        $targeting = Arr::only($validated, array_keys($this->svc->recipientTargetingRules()));

        $issuance = DB::transaction(function () use ($validated, $committee, $user, $year, $month, $targeting) {
            [$controlNumber, $seriesNo] = $this->svc->nextControlNumber($validated['type'], $year, $month, $committee);

            $path = $filename = $mime = null;
            if (! empty($validated['scan_base64'])) {
                $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $validated['scan_base64']), true);
                abort_if($raw === false, 422, 'The uploaded document is not valid base64 data.');
                abort_if(strlen($raw) > 20 * 1024 * 1024, 422, 'The uploaded document may not exceed 20 MB.');
                $ext = match ($validated['scan_mime'] ?? '') {
                    'application/pdf' => 'pdf', 'image/png' => 'png', default => 'jpg',
                };
                $path     = 'issuances/scans/' . $controlNumber . '.' . $ext;
                $filename = $validated['scan_filename'] ?? ($controlNumber . '.' . $ext);
                $mime     = $validated['scan_mime'];
                Storage::disk('s3')->put($path, $raw);
            }

            return Issuance::create([
                'type'                => $validated['type'],
                'control_number'      => $controlNumber,
                'series_no'           => $seriesNo,
                'year'                => $year,
                'month'               => $month,
                'title'               => $validated['title'],
                'content'             => $validated['content'] ?? null,
                'attachment_path'     => $path,
                'attachment_filename' => $filename,
                'attachment_mime'     => $mime,
                'recipient_type'      => $this->svc->summarizeSelectedTypes($validated),
                'status'              => 'draft',
                'created_by'          => $user->id,
                'issuer_committee_id' => $committee->id,
                'approval_mode'       => $this->modeFor($validated['type']),
                'pending_recipients'  => $targeting,
            ]);
        });

        AuditLogger::log([
            'action' => 'committee_issuance_drafted', 'auditable_type' => Issuance::class, 'auditable_id' => $issuance->id,
            'new_values' => ['committee_id' => $committee->id, 'control_number' => $issuance->control_number],
        ]);

        if ($wantsFinal) {
            return $this->finalize($request, $committee, $issuance);
        }

        return redirect()->route('issuances.show', $issuance->id)->with('success', "Draft {$issuance->control_number} saved.");
    }

    /** Edit a draft, or an issuance OCD returned for revision. The type (and so the control number) stays fixed. */
    public function edit(Request $request, Committee $committee, Issuance $issuance): Response
    {
        abort_unless($issuance->issuer_committee_id === $committee->id, 404);
        $user = $request->user();
        abort_unless($this->access->canDraftIssuance($user, $committee), 403);
        abort_unless($issuance->isEditable(), 422, 'Only drafts (or issuances returned by OCD) can be edited.');

        $types = IssuanceType::availableForCommittee($committee->id);
        // The current type must stay selectable even if it was disabled after drafting.
        $labels = $types->pluck('label', 'code')->all() + [$issuance->type => $issuance->type_label];

        return Inertia::render('Issuances/Create', array_merge([
            'typeLabels'   => $labels,
            'typeModes'    => $types->mapWithKeys(fn ($t) => [$t->code => $t->committee_mode ?? 'ocd'])->all(),
            'committee'    => ['id' => $committee->id, 'name' => $committee->name, 'issuance_code' => $committee->issuance_code],
            'canSign'      => $this->access->canSignIssuance($user, $committee),
            'editing'      => [
                'id'            => $issuance->id,
                'control_number'=> $issuance->control_number,
                'type'          => $issuance->type,
                'title'         => $issuance->title,
                'content'       => $issuance->content,
                'has_scan'      => (bool) $issuance->attachment_path,
                'scan_filename' => $issuance->attachment_filename,
                'targeting'     => $issuance->pending_recipients ?? [],
                'return_reason' => $issuance->return_reason,
            ],
            'offices'      => \App\Models\Office::orderBy('name')->get(['id', 'name']),
            'divisions'    => \App\Models\Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name', 'acronym']),
            'users'        => User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'office_id', 'position']),
            'hasPin'       => ! empty($user->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($user),
        ], $this->svc->recipientTargetingOptions()));
    }

    public function update(Request $request, Committee $committee, Issuance $issuance): RedirectResponse
    {
        abort_unless($issuance->issuer_committee_id === $committee->id, 404);
        $user = $request->user();
        abort_unless($this->access->canDraftIssuance($user, $committee), 403);
        abort_unless($issuance->isEditable(), 422, 'Only drafts (or issuances returned by OCD) can be edited.');

        $validated = $request->validate(array_merge([
            'title'          => 'required|string|max:500',
            'content'        => 'nullable|string',
            'scan_base64'    => 'nullable|string',
            'scan_filename'  => 'nullable|string|max:255',
            'scan_mime'      => 'required_with:scan_base64|nullable|string|in:application/pdf,image/jpeg,image/png',
            'should_release' => 'nullable|boolean',
            'pin'            => 'nullable|string',
        ], $this->svc->recipientTargetingRules()));

        $this->svc->assertHasRecipientSelection($validated);

        $wantsFinal = (bool) ($validated['should_release'] ?? false);
        if ($wantsFinal) {
            abort_unless($this->access->canSignIssuance($user, $committee), 403, 'Only the committee chair or co-chair can sign and release.');
            $this->assertPin($user, $validated['pin'] ?? null);
        }

        $changes = [
            'title'              => $validated['title'],
            'recipient_type'     => $this->svc->summarizeSelectedTypes($validated),
            'pending_recipients' => Arr::only($validated, array_keys($this->svc->recipientTargetingRules())),
        ];

        if (! empty($validated['scan_base64'])) {
            $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $validated['scan_base64']), true);
            abort_if($raw === false, 422, 'The uploaded document is not valid base64 data.');
            abort_if(strlen($raw) > 20 * 1024 * 1024, 422, 'The uploaded document may not exceed 20 MB.');
            $ext = match ($validated['scan_mime']) { 'application/pdf' => 'pdf', 'image/png' => 'png', default => 'jpg' };
            $path = 'issuances/scans/' . $issuance->control_number . '.' . $ext;
            if ($issuance->attachment_path && $issuance->attachment_path !== $path) {
                Storage::disk('s3')->delete($issuance->attachment_path);
            }
            Storage::disk('s3')->put($path, $raw);
            $changes += ['attachment_path' => $path, 'attachment_filename' => $validated['scan_filename'] ?? basename($path), 'attachment_mime' => $validated['scan_mime'], 'content' => null];
        } elseif (! empty($validated['content'])) {
            // Switched to (or stayed in) the editor: drop any previously attached scan.
            if ($issuance->attachment_path) {
                Storage::disk('s3')->delete($issuance->attachment_path);
            }
            $changes += ['content' => $validated['content'], 'attachment_path' => null, 'attachment_filename' => null, 'attachment_mime' => null];
        }

        $issuance->update($changes);
        AuditLogger::logModelEvent($issuance, 'updated');

        if ($wantsFinal) {
            return $this->finalize($request, $committee, $issuance->fresh());
        }

        return redirect()->route('issuances.show', $issuance->id)->with('success', 'Draft updated.');
    }

    /** Sign + release (direct types) or sign + send to OCD (approval types) for an existing draft / returned issuance. */
    public function submit(Request $request, Committee $committee, Issuance $issuance): RedirectResponse
    {
        abort_unless($issuance->issuer_committee_id === $committee->id, 404);
        abort_unless($this->access->canSignIssuance($request->user(), $committee), 403, 'Only the committee chair or co-chair can sign and release.');
        abort_unless($issuance->isEditable(), 422, 'Only drafts (or issuances returned by OCD) can be submitted.');
        $request->validate(['pin' => 'nullable|string']);

        return $this->finalize($request, $committee, $issuance);
    }

    public function destroy(Request $request, Committee $committee, Issuance $issuance): RedirectResponse
    {
        abort_unless($issuance->issuer_committee_id === $committee->id, 404);
        abort_unless($this->access->canDraftIssuance($request->user(), $committee), 403);
        abort_unless($issuance->isEditable(), 422, 'Only drafts can be deleted. Submitted or released issuances are archived by OCD.');

        $path = $issuance->attachment_path;
        AuditLogger::logModelEvent($issuance, 'deleted');
        $issuance->delete();
        if ($path) {
            Storage::disk('s3')->delete($path);
        }

        return redirect()->route('pm-committees.show', ['committee' => $committee->id, 'tab' => 'issuances'])->with('success', 'Draft deleted.');
    }

    // ── Release paths ─────────────────────────────────────────────────────────

    private function finalize(Request $request, Committee $committee, Issuance $issuance): RedirectResponse
    {
        $user = $request->user();
        $this->assertPin($user, $request->input('pin'));

        $targeting = $issuance->pending_recipients ?? [];
        $this->svc->assertHasRecipientSelection($targeting);

        $mode = $this->modeFor($issuance->type);
        $issuance->forceFill(['approval_mode' => $mode, 'submitted_at' => now(), 'submitted_by' => $user->id, 'returned_at' => null, 'return_reason' => null]);

        if ($mode === 'direct') {
            $issuance->save();
            $this->svc->publish($issuance, $targeting);
            $issuance->update(['pending_recipients' => null]);
            AuditLogger::log(['action' => 'issuance_released', 'auditable_type' => Issuance::class, 'auditable_id' => $issuance->id,
                'new_values' => ['status' => 'released', 'committee_id' => $committee->id]]);
            $this->sign($request, $issuance, 'release');
            $this->dispatchRelease($issuance);

            return redirect()->route('issuances.show', $issuance->id)->with('success', "{$issuance->control_number} signed and released.");
        }

        // OCD approval path: freeze the content (hash) and queue it for OCD.
        $issuance->content_hash = $this->svc->computeHash($issuance);
        $issuance->status = 'pending_approval';
        $issuance->save();
        $this->sign($request, $issuance, 'submit');

        AuditLogger::log(['action' => 'committee_issuance_submitted', 'auditable_type' => Issuance::class, 'auditable_id' => $issuance->id,
            'new_values' => ['committee_id' => $committee->id]]);

        User::havingPermission('issuances.manage')->where('status', '<>', 'inactive')->get()->each(function (User $ocd) use ($issuance, $committee) {
            try {
                NotificationService::notifyUser($ocd, 'Committee Issuance', $issuance->control_number, "For OCD approval — {$committee->name}", route('issuances.show', $issuance->id));
            } catch (\Throwable $e) {
                logger()->warning('Committee issuance approval notice failed', ['user_id' => $ocd->id, 'error' => $e->getMessage()]);
            }
        });

        return redirect()->route('issuances.show', $issuance->id)->with('success', "{$issuance->control_number} signed and sent to OCD for approval.");
    }

    private function sign(Request $request, Issuance $issuance, string $stage): void
    {
        try {
            $this->performSign($request, Issuance::class, $issuance->id, $stage, "{$issuance->type_label}: {$issuance->title}", $issuance->content_hash);
        } catch (\Throwable $e) {
            logger()->error('Committee issuance sign failed', ['id' => $issuance->id, 'error' => $e->getMessage()]);
        }
    }

    private function dispatchRelease(Issuance $issuance): void
    {
        try {
            ProcessIssuanceRelease::dispatch($issuance->id);
        } catch (\Throwable $e) {
            logger()->error('Committee issuance release dispatch failed', ['id' => $issuance->id, 'error' => $e->getMessage()]);
        }
    }

    private function modeFor(string $type): string
    {
        return IssuanceType::find($type)?->committee_mode === 'direct' ? 'direct' : 'ocd';
    }

    private function assertPin(User $user, ?string $pin): void
    {
        if (! empty($user->signature_pin) && (empty($pin) || ! $this->sigService->verifyPin($user, $pin))) {
            throw ValidationException::withMessages(['pin' => 'The digital signature PIN is incorrect.']);
        }
    }

    // ── Committee issuance code + committee-owned types ───────────────────────

    public function updateCode(Request $request, Committee $committee): RedirectResponse
    {
        abort_unless($this->canManageTypes($request->user(), $committee), 403);

        $data = $request->validate([
            'issuance_code' => ['required', 'string', 'regex:/^[A-Z0-9]{2,8}$/', Rule::unique('committees', 'issuance_code')->ignore($committee->id)],
        ]);

        $hasIssued = Issuance::where('issuer_committee_id', $committee->id)->exists();
        if ($hasIssued && $committee->issuance_code !== $data['issuance_code']) {
            throw ValidationException::withMessages(['issuance_code' => 'The code is already printed on issued control numbers and can no longer change.']);
        }

        $committee->update(['issuance_code' => $data['issuance_code']]);

        return back()->with('success', 'Issuance code saved.');
    }

    public function storeType(Request $request, Committee $committee): RedirectResponse
    {
        abort_unless($this->canManageTypes($request->user(), $committee), 403);
        abort_if(empty($committee->issuance_code), 422, 'Set the committee issuance code first.');

        $data = $request->validate([
            'code'           => ['required', 'string', 'regex:/^[A-Z0-9]{2,8}$/'],
            'label'          => 'required|string|max:100',
            'description'    => 'nullable|string|max:500',
            'series_padding' => 'required|integer|min:1|max:6',
        ]);

        $code = $committee->issuance_code . '.' . $data['code'];
        if (strlen($code) > 20 || IssuanceType::whereKey($code)->exists()) {
            throw ValidationException::withMessages(['code' => 'That type code is taken or too long for this committee.']);
        }

        IssuanceType::create([
            'code' => $code, 'label' => $data['label'], 'description' => $data['description'] ?? null,
            'series_padding' => $data['series_padding'], 'is_active' => true,
            'committee_id' => $committee->id,
            'committee_mode' => 'ocd', // committee-defined types need OCD approval until OCD opens them to direct release
            'created_by' => $request->user()->id,
        ]);
        IssuanceType::clearCache();

        return back()->with('success', 'Issuance type added. It goes to OCD for approval before release.');
    }

    public function updateType(Request $request, Committee $committee, string $code): RedirectResponse
    {
        abort_unless($this->canManageTypes($request->user(), $committee), 403);
        $type = IssuanceType::where('committee_id', $committee->id)->findOrFail($code);

        $data = $request->validate([
            'label'          => 'sometimes|string|max:100',
            'description'    => 'nullable|string|max:500',
            'series_padding' => 'sometimes|integer|min:1|max:6',
            'is_active'      => 'sometimes|boolean',
        ]);

        if (array_key_exists('is_active', $data) && ! $data['is_active'] && Issuance::where('type', $code)->exists()) {
            throw ValidationException::withMessages(['is_active' => 'A type that already has issuances cannot be disabled.']);
        }

        $type->update($data);
        IssuanceType::clearCache();

        return back()->with('success', 'Issuance type updated.');
    }

    public function destroyType(Request $request, Committee $committee, string $code): RedirectResponse
    {
        abort_unless($this->canManageTypes($request->user(), $committee), 403);
        $type = IssuanceType::where('committee_id', $committee->id)->findOrFail($code);

        if (Issuance::where('type', $code)->exists()) {
            throw ValidationException::withMessages(['code' => 'A type that already has issuances cannot be deleted.']);
        }

        $type->delete();
        IssuanceType::clearCache();

        return back()->with('success', 'Issuance type deleted.');
    }

    private function canManageTypes(User $user, Committee $committee): bool
    {
        return ! $committee->isRevoked() && ($this->access->isAdmin($user) || $this->access->isChair($user, $committee));
    }
}
