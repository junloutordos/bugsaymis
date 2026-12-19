<?php

namespace App\Services\IHeat;

use App\Models\DigitalSignature;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\IHeat\Signoff;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\HR\HazardCommitteeService;
use Illuminate\Validation\ValidationException;

/**
 * Digital signatures in iHEAT. Three things are signed, each sealing a hash of what the signer actually saw:
 *  - the employee's submission (answers, workstation, declared scores, revision);
 *  - each committee member's approval (the same plus the committee's adjustments, final scores and their remarks);
 *  - the cycle roster, by every member of the Hazard Allowance Committee.
 * Change the content afterwards and the signature reads "changed": it stops vouching and has to be given again.
 */
class IHeatSigningService
{
    public const SUBMITTED = 'employee_submitted';
    public const APPROVED  = 'reviewer_approved';
    public const ROSTER    = 'roster_certified';

    public const SIGNED    = 'signed';
    public const PENDING   = 'pending';
    public const CHANGED   = 'changed';
    public const UNSIGNED  = 'unsigned'; // finished before e-signing existed, or signed outside this flow

    public function __construct(
        private DigitalSignatureService $signatures,
        private HazardCommitteeService $committee,
        private ReportService $reports,
    ) {}

    /** Refuses (422 on `pin`) unless the signer gave a valid PIN or passkey. Call before any state change. */
    public function assertPin(User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);
    }

    // ── Sealing ─────────────────────────────────────────────────────────────

    public function signSubmission(Assessment $a, User $by): DigitalSignature
    {
        return $this->signatures->sign($by, Assessment::class, $a->id, 'iHEAT self-assessment '.$a->reference(), $this->submissionContent($a), [
            'stage' => self::SUBMITTED, 'revision' => $a->revision,
        ]);
    }

    public function signApproval(Assessment $a, User $reviewer): DigitalSignature
    {
        return $this->signatures->sign($reviewer, Assessment::class, $a->id, 'iHEAT approval '.$a->reference(), $this->approvalContent($a, $reviewer->id), [
            'stage' => self::APPROVED, 'revision' => $a->revision,
        ]);
    }

    /** One committee member certifies the cycle roster. Only seats on the linked committee may. */
    public function signRoster(Cycle $cycle, User $by, ?string $pin, string $expectedHash): DigitalSignature
    {
        abort_unless($this->committee->isMember($by), 403, 'Only members of the Hazard Allowance Committee sign the roster.');

        // What is sealed is exactly what the signer was looking at: the same content string is compared, then signed.
        $content = $this->rosterContent($cycle);
        if (! hash_equals(hash('sha256', $content), $expectedHash)) {
            throw ValidationException::withMessages(['roster' => 'The roster changed since you opened it. Reload the page and read it again before signing.']);
        }
        $this->assertPin($by, $pin);

        return $this->signatures->sign($by, Cycle::class, $cycle->id, 'iHEAT roster '.$cycle->name, $content, [
            'stage' => self::ROSTER,
        ]);
    }

    // ── What is sealed ──────────────────────────────────────────────────────

    public function submissionContent(Assessment $a): string
    {
        return $this->canonical([
            'ref' => $a->reference(), 'revision' => $a->revision, 'workstation' => $a->workstation,
            'answers' => $a->answers, 'declared_scores' => $a->declared_scores, 'declared_index' => (string) $a->declared_index,
            'feedback' => $a->feedback, 'evidence' => $a->evidence_key,
        ]);
    }

    public function approvalContent(Assessment $a, int $reviewerId): string
    {
        $remarks = Signoff::where('assessment_id', $a->id)->where('user_id', $reviewerId)->value('remarks');

        return $this->canonical([
            'ref' => $a->reference(), 'revision' => $a->revision, 'reviewer' => $reviewerId, 'workstation' => $a->workstation,
            'answers' => $a->answers, 'adjustments' => $a->adjustments, 'final_scores' => $a->final_scores,
            'final_index' => (string) $a->final_index, 'category' => $a->category, 'remarks' => $remarks,
            'feedback' => $a->feedback, 'evidence' => $a->evidence_key,
        ]);
    }

    public function rosterContent(Cycle $cycle): string
    {
        $report = $this->reports->roster($cycle);

        return $this->canonical([
            'cycle' => $cycle->id, 'name' => $cycle->name, 'totals' => $report['totals'],
            'rows' => collect($report['divisions'])->flatMap(fn ($d) => collect($d['rows'])->map(fn ($r) => [
                $r['id'], $r['status'], $r['revision'], $r['division'], $r['name'], $r['position'], $r['workstation'],
                $r['a'], $r['b'], $r['c'], $r['d'], $r['e'], (string) $r['index'], $r['category'],
            ]))->sortBy(0)->values()->all(),
        ]);
    }

    // ── What the screens and PDFs show ──────────────────────────────────────

    /** The employee's slot plus one slot per committee reviewer of this assessment. */
    public function assessmentBlock(Assessment $a): array
    {
        $a->loadMissing('user', 'signoffs.user');
        $sigs = $a->signatures()->with('signer')->orderByDesc('signed_at')->orderByDesc('id')->get();

        $employee = $this->slot($a->user, 'Employee', $sigs, self::SUBMITTED, $this->submissionContent($a), 'Submitted by');

        $roles = $this->committee->signatories()->keyBy('user_id');
        $reviewers = $a->signoffs->isNotEmpty()
            ? $a->signoffs->sortBy('id')->map(fn (Signoff $s) => ['user' => $s->user, 'approved' => $s->decision === Signoff::APPROVED])
            : $this->committee->roster()->reject(fn ($m) => $m['user_id'] === $a->user_id)
                ->map(fn ($m) => ['user' => User::find($m['user_id']), 'approved' => false]);

        $committee = $reviewers->filter(fn ($r) => $r['user'])->map(function ($r) use ($a, $sigs, $roles) {
            $role = in_array($roles[$r['user']->id]['role'] ?? 'member', ['chair', 'head'], true) ? 'Chair' : 'Member';
            $slot = $this->slot($r['user'], $role, $sigs, self::APPROVED, $r['approved'] ? $this->approvalContent($a, $r['user']->id) : null, 'Approved by');
            if (! $r['approved']) {
                $slot['state'] = self::PENDING; // a decision that was reset (adjusted, resubmitted) leaves the old signature behind: it no longer counts
                $slot['image'] = $slot['signed_at'] = $slot['token'] = null;
            }

            return $slot;
        })->values()->all();

        return ['employee' => $employee, 'committee' => $committee];
    }

    /** One slot per committee member for the cycle roster, plus how far along it is. */
    public function rosterBlock(Cycle $cycle): array
    {
        $sigs    = $cycle->signatures()->with('signer')->orderByDesc('signed_at')->orderByDesc('id')->get();
        $content = $this->rosterContent($cycle);
        $slots   = $this->committee->roster()->map(function ($m) use ($sigs, $content) {
            $user = User::find($m['user_id']);

            if (! $user) {
                return null;
            }
            $slot = $this->slot($user, in_array($m['committee_role'], ['chairperson', 'co_chair'], true) ? 'Chair' : 'Member', $sigs, self::ROSTER, $content, 'Certified by');

            return $slot['state'] === self::UNSIGNED ? array_merge($slot, ['state' => self::PENDING]) : $slot; // a roster member who has not signed yet is awaited, not "unsigned"
        })->filter()->values()->all();

        $signed = collect($slots)->where('state', self::SIGNED)->count();

        return [
            'slots' => $slots, 'signed' => $signed, 'of' => count($slots), 'hash' => hash('sha256', $content),
            'state' => $signed === 0 ? 'draft' : ($signed === count($slots) ? 'certified' : 'partial'),
        ];
    }

    /**
     * @param \Illuminate\Support\Collection<int,DigitalSignature> $sigs newest first
     * @param string|null $content what the signature must match to still count; null = not expected yet
     */
    private function slot(User $user, string $role, $sigs, string $stage, ?string $content, string $caption): array
    {
        $sig = $sigs->first(fn (DigitalSignature $s) => $s->signer_id === $user->id && ($s->metadata['stage'] ?? null) === $stage);
        $base = [
            'user_id' => $user->id, 'name' => $user->name, 'position' => $user->position, 'role' => $role, 'caption' => $caption,
            'state' => self::UNSIGNED, 'image' => null, 'signed_at' => null, 'token' => null,
        ];
        if (! $sig) {
            return $base;
        }

        $valid = $content !== null
            && hash_equals($sig->document_hash, hash('sha256', $content))
            && $this->signatures->verify($sig->verification_token) !== null;

        return array_merge($base, [
            'state'     => $valid ? self::SIGNED : self::CHANGED,
            'image'     => $valid ? $this->signatures->getSignatureDataUri($user) : null,
            'signed_at' => DigitalSignatureService::formatSignedAt($sig->signed_at),
            'token'     => $sig->verification_token,
        ]);
    }

    /**
     * Whether a signature still vouches for the document: 'current', 'changed' (the content moved on after it was
     * given, and it is the signer's latest) or 'superseded' (the signer signed again, or their approval was reset).
     */
    public function standing(DigitalSignature $sig): string
    {
        $stage = $sig->metadata['stage'] ?? null;
        $latest = DigitalSignature::where('signable_type', $sig->signable_type)->where('signable_id', $sig->signable_id)
            ->where('signer_id', $sig->signer_id)->get()->filter(fn ($s) => ($s->metadata['stage'] ?? null) === $stage)
            ->sortByDesc(fn ($s) => [$s->signed_at, $s->id])->first();

        $content = null;
        if ($sig->signable_type === Assessment::class && ($a = Assessment::find($sig->signable_id))) {
            $content = match ($stage) {
                self::SUBMITTED => $this->submissionContent($a),
                self::APPROVED  => Signoff::where('assessment_id', $a->id)->where('user_id', $sig->signer_id)->where('decision', Signoff::APPROVED)->exists()
                    ? $this->approvalContent($a, $sig->signer_id) : null,
                default => null,
            };
        } elseif ($sig->signable_type === Cycle::class && ($c = Cycle::find($sig->signable_id)) && $stage === self::ROSTER) {
            $content = $this->rosterContent($c);
        }

        if ($latest?->id !== $sig->id) {
            return 'superseded';
        }
        if ($content === null) {
            return $stage === self::APPROVED ? 'superseded' : 'changed';
        }

        return hash_equals($sig->document_hash, hash('sha256', $content)) && $this->signatures->verify($sig->verification_token) !== null ? 'current' : 'changed';
    }

    /** The QR footer for a printed iHEAT document: counts only signatures that still vouch for it, or null when none do. */
    public function footer(string $signableType, int $signableId, ?int $onlySigner = null): ?array
    {
        $current = DigitalSignature::where('signable_type', $signableType)->where('signable_id', $signableId)
            ->when($onlySigner, fn ($q) => $q->where('signer_id', $onlySigner))
            ->orderByDesc('signed_at')->orderByDesc('id')->get()
            ->filter(fn (DigitalSignature $s) => $this->standing($s) === 'current');
        if ($current->isEmpty()) {
            return null;
        }

        // The QR points at a signature that is part of this print, never at someone who is not shown on it.
        $footer = $this->signatures->documentFooter($signableType, $signableId, route('document.verify', $current->first()->verification_token));

        return $footer ? array_merge($footer, ['count' => $current->count()]) : null;
    }

    private function canonical(array $data): string
    {
        $sort = function ($v) use (&$sort) {
            if (is_array($v)) {
                ksort($v);

                return array_map($sort, $v);
            }

            return $v;
        };

        return json_encode($sort($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
