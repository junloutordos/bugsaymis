<?php

namespace App\Services\IHeat;

use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\IHeat\Event;
use App\Models\IHeat\Rubric;
use App\Models\IHeat\Signoff;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\HR\HazardCommitteeService;
use App\Services\NotificationService;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Every iHEAT status change goes through here: draft → submitted → under review →
 * approved | returned | declined, plus adjustments and cycles. Refusals are
 * DomainExceptions with a plain-language message the controllers show as-is.
 */
class IHeatWorkflowService
{
    public const COMPONENTS = ['a', 'b', 'c', 'd', 'e'];

    public function __construct(
        private Scorer $scorer,
        private HazardCommitteeService $committee,
        private EvidenceStore $evidence,
        private IHeatSigningService $signing,
    ) {}

    // ── Employee side ───────────────────────────────────────────────────────

    public function startOrGet(User $employee, Cycle $cycle): Assessment
    {
        $existing = Assessment::where('cycle_id', $cycle->id)->where('user_id', $employee->id)->first();
        if ($existing) {
            return $existing;
        }
        if (! $cycle->isOpen()) {
            throw new DomainException('This assessment cycle is closed.');
        }

        return DB::transaction(function () use ($employee, $cycle) {
            $a = Assessment::create(['cycle_id' => $cycle->id, 'user_id' => $employee->id, 'status' => Assessment::DRAFT]);
            $this->record($a, $employee, 'started');

            return $a;
        });
    }

    /** Store one supporting file (JPG, PNG, WebP or PDF, 5 MB max) for an assessment still in the employee's hands. */
    public function attachEvidence(Assessment $a, User $by, string $dataUri): Assessment
    {
        return DB::transaction(function () use ($a, $by, $dataUri) {
            $a = $this->lock($a);
            $this->assertOwnerCanEdit($a, $by, allowSubmitted: true);
            $a->update(['evidence_key' => $this->evidence->store($a->id, $dataUri)]);

            return $a->fresh();
        });
    }

    public function saveDraft(Assessment $a, User $by, array $answers, ?string $workstation): Assessment
    {
        return DB::transaction(function () use ($a, $by, $answers, $workstation) {
            $a = $this->lock($a);
            $this->assertOwnerCanEdit($a, $by);

            $a->update([
                'answers'     => $this->cleanAnswers($a->cycle->rubric->data, $answers),
                'workstation' => $workstation !== null ? trim($workstation) : null,
            ]);

            return $a->fresh();
        });
    }

    /**
     * Corrects a SUBMITTED assessment before the committee has started reviewing it. All-or-nothing: the answers are
     * re-scored and replaced in one step, so reviewers never see half-edited numbers. Once a reviewer opens it, it is locked.
     */
    public function revise(Assessment $a, User $by, array $answers, ?string $workstation, ?string $feedback, ?string $pin = null): Assessment
    {
        $this->signing->assertPin($by, $pin); // before anything changes: a correction is signed again

        $a = DB::transaction(function () use ($a, $by, $answers, $workstation, $feedback) {
            $a = $this->lock($a);
            if ($a->user_id !== $by->id) {
                throw new DomainException('You can only change your own assessment.');
            }
            if ($a->status !== Assessment::SUBMITTED) {
                throw new DomainException($a->status === Assessment::UNDER_REVIEW
                    ? 'The committee has already started reviewing this assessment, so it can no longer be edited.'
                    : 'This assessment cannot be edited in its current status.');
            }
            if (! $a->cycle->isOpen()) {
                throw new DomainException('This assessment cycle is closed.');
            }
            if (trim((string) $workstation) === '') {
                throw new DomainException('Please enter your specific workstation.');
            }

            $rubric = $a->rubric_snapshot;
            $clean  = $this->cleanAnswers($rubric, $answers);
            try {
                $result = $this->scorer->score($rubric, $clean);
            } catch (InvalidArgumentException $e) {
                throw new DomainException($e->getMessage());
            }
            $scores = $this->scoresOf($result);

            $a->update([
                'answers'         => $clean,
                'workstation'     => trim((string) $workstation),
                'declared_scores' => $scores,
                'final_scores'    => $scores,
                'declared_index'  => $result['index'],
                'final_index'     => $result['index'],
                'category'        => $result['category'],
                'feedback'        => $feedback !== null && trim($feedback) !== '' ? trim($feedback) : null,
                'revision'        => $a->revision + 1,
            ]);
            $this->record($a, $by, 'edited', null, ['index' => $result['index']]);
            $this->signing->signSubmission($a->fresh(), $by);

            AuditLogger::log([
                'action' => 'iheat_edited', 'auditable_type' => Assessment::class, 'auditable_id' => $a->id,
                'new_values' => ['reference' => $a->reference(), 'declared_index' => $result['index']],
            ]);

            return $a->fresh(['events']);
        });

        $this->notify($this->reviewerIds($a), $a, 'Updated by the employee', url('/iheat/review/'.$a->id));
        $this->tellOwner($a, 'edited', 'You updated your assessment · declared '.$this->resultText($a->declared_index), null);

        return $a;
    }

    public function submit(Assessment $a, User $by, bool $consent, ?string $feedback, ?string $pin = null): Assessment
    {
        $this->signing->assertPin($by, $pin); // before anything changes: nothing is submitted and left unsigned

        [$a, $resubmitted] = DB::transaction(function () use ($a, $by, $consent, $feedback) {
            $a = $this->lock($a);
            $this->assertOwnerCanEdit($a, $by);

            if (! $consent) {
                throw new DomainException('Please accept the Data Privacy Notice before submitting.');
            }
            if (trim((string) $a->workstation) === '') {
                throw new DomainException('Please enter your specific workstation.');
            }

            $rubric = $a->cycle->rubric->data;
            try {
                $result = $this->scorer->score($rubric, (array) $a->answers);
            } catch (InvalidArgumentException $e) {
                throw new DomainException($e->getMessage());
            }

            $resubmitted = $a->status === Assessment::RETURNED;
            $scores      = $this->scoresOf($result);

            $a->signoffs()->delete();
            $a->update([
                'status'          => Assessment::SUBMITTED,
                'revision'        => $a->revision + 1,
                'declared_scores' => $scores,
                'final_scores'    => $scores,
                'declared_index'  => $result['index'],
                'final_index'     => $result['index'],
                'category'        => $result['category'],
                'adjustments'     => null,
                'rubric_snapshot' => $rubric,
                'signatories'     => null,
                'consent_at'      => now(),
                'feedback'        => $feedback !== null && trim($feedback) !== '' ? trim($feedback) : null,
                'submitted_at'    => now(),
                'decided_at'      => null,
            ]);
            $this->record($a, $by, $resubmitted ? 'resubmitted' : 'submitted', null, ['index' => $result['index']]);
            $this->signing->signSubmission($a->fresh(), $by);

            return [$a, $resubmitted];
        });

        AuditLogger::log([
            'action' => 'iheat_submitted', 'auditable_type' => Assessment::class, 'auditable_id' => $a->id,
            'new_values' => ['reference' => $a->reference(), 'resubmitted' => $resubmitted],
        ]);

        $this->notify($this->reviewerIds($a), $a, $resubmitted ? 'Resubmitted for your review' : 'For your review', url('/iheat/review/'.$a->id));

        $declared = $this->resultText($a->declared_index);
        $this->tellOwner($a, 'submitted', ($resubmitted ? 'Resubmitted for review' : 'Submitted for review').' · declared '.$declared, null);

        return $a->fresh(['events']);
    }

    /** A declined assessment goes back to draft (answers kept) so the employee can try again within the same open cycle. */
    public function restart(Assessment $a, User $by): Assessment
    {
        return DB::transaction(function () use ($a, $by) {
            $a = $this->lock($a);
            if ($a->user_id !== $by->id) {
                throw new DomainException('You can only change your own assessment.');
            }
            if ($a->status !== Assessment::DECLINED) {
                throw new DomainException('Only a declined assessment can be started over.');
            }
            if (! $a->cycle->isOpen()) {
                throw new DomainException('This assessment cycle is closed.');
            }

            $a->signoffs()->delete();
            $a->update([
                'status' => Assessment::DRAFT, 'revision' => $a->revision + 1,
                'declared_scores' => null, 'final_scores' => null, 'declared_index' => null, 'final_index' => null,
                'category' => null, 'adjustments' => null, 'rubric_snapshot' => null, 'signatories' => null,
                'consent_at' => null, 'submitted_at' => null, 'decided_at' => null,
            ]);
            $this->record($a, $by, 'restarted');

            return $a->fresh(['events']);
        });
    }

    // ── Committee side ──────────────────────────────────────────────────────

    public function beginReview(Assessment $a, User $reviewer): Assessment
    {
        if ($a->user_id === $reviewer->id) {
            throw new DomainException('You cannot review your own assessment.');
        }

        $began = false;
        $started = DB::transaction(function () use ($a, $reviewer, &$began) {
            $a = $this->lock($a);

            if ($a->status === Assessment::UNDER_REVIEW) {
                return $a;
            }
            if ($a->status !== Assessment::SUBMITTED) {
                throw new DomainException('This assessment is not waiting for review.');
            }
            if (! $this->committee->isLinked() || $this->committee->isRevoked()) {
                throw new DomainException('No active committee is linked to review iHEAT assessments. Link the Hazard Allowance Committee in Hazard Pay first.');
            }
            $reviewerIds = $this->reviewerIds($a);
            if ($reviewerIds->isEmpty()) {
                throw new DomainException('The linked committee has no other active members to review this assessment.');
            }

            $a->update(['status' => Assessment::UNDER_REVIEW]);
            foreach ($reviewerIds as $id) {
                $a->signoffs()->create(['user_id' => $id, 'decision' => Signoff::PENDING]);
            }
            $this->record($a, $reviewer, 'review_started');
            $began = true;

            return $a->fresh(['signoffs']);
        });

        if ($began) {
            $this->tellOwner($started, 'review_started', 'The committee has started reviewing your assessment', null);
        }

        return $started;
    }

    /**
     * @param int|array $newValue  A, C, D: 1–5. B: [hazardKey => 1–5] for all seven types. E: [conditionKey, …].
     */
    public function adjust(Assessment $a, User $reviewer, int $revision, string $component, int|array $newValue, string $reason): Assessment
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new DomainException('Give a reason (at least 5 characters) for the adjustment.');
        }
        if (! in_array($component, self::COMPONENTS, true)) {
            throw new DomainException('Unknown component.');
        }

        $note = [];
        $result = DB::transaction(function () use ($a, $reviewer, $component, $newValue, $reason, $revision, &$note) {
            $a = $this->lock($a);
            $this->assertReviewer($a, $reviewer);
            $this->assertRevision($a, $revision);
            $scoreBefore = ($a->final_scores ?? $a->declared_scores)[$component] ?? null;

            $rubric = $a->rubric_snapshot;
            $before = $this->effectiveAnswers($a);
            $after  = $before;
            $after[$component] = $newValue;

            try {
                $result = $this->scorer->score($rubric, $after);
            } catch (InvalidArgumentException $e) {
                throw new DomainException($e->getMessage());
            }

            $adjustments = (array) $a->adjustments;
            $adjustments[$component] = ['value' => $newValue, 'reason' => $reason, 'by' => $reviewer->id, 'at' => now()->toIso8601String()];

            $a->update([
                'revision'     => $a->revision + 1,
                'adjustments'  => $adjustments,
                'final_scores' => $this->scoresOf($result),
                'final_index'  => $result['index'],
                'category'     => $result['category'],
            ]);
            // The members approved different numbers: everyone signs off again.
            $a->signoffs()->update(['decision' => Signoff::PENDING, 'remarks' => null, 'decided_at' => null]);
            $scoreAfter = $this->scoresOf($result)[$component];
            $this->record($a, $reviewer, 'adjusted', $reason, ['component' => $component, 'from' => $before[$component] ?? null, 'to' => $newValue, 'score_from' => $scoreBefore, 'score_to' => $scoreAfter, 'index' => $result['index']]);
            $note = ['component' => $component, 'from' => $scoreBefore, 'to' => $scoreAfter];

            AuditLogger::log([
                'action' => 'iheat_adjusted', 'auditable_type' => Assessment::class, 'auditable_id' => $a->id,
                'new_values' => ['reference' => $a->reference(), 'component' => $component, 'reason' => $reason, 'final_index' => $result['index']],
            ]);

            return $a->fresh(['signoffs', 'events']);
        });

        $title = AssessmentPresenter::COMPONENT_TITLES[$note['component']];
        $this->tellOwner($result, 'adjusted', "Score adjusted · {$title}: {$note['from']} to {$note['to']} · provisional index ".$this->resultText($result->final_index, $result->category), $reason, ['change' => $note]);

        return $result;
    }

    /**
     * @param array<string,string> $componentComments  component letter => comment shown to the employee
     * @param int $revision  The revision the reviewer was looking at; refused if the assessment has changed since.
     */
    public function decide(Assessment $a, User $reviewer, int $revision, string $decision, ?string $remarks, array $componentComments = [], ?string $pin = null): Assessment
    {
        if (! in_array($decision, [Signoff::APPROVED, Signoff::RETURNED, Signoff::DECLINED], true)) {
            throw new DomainException('Unknown decision.');
        }
        $remarks = trim((string) $remarks);
        if ($decision !== Signoff::APPROVED && mb_strlen($remarks) < 5) {
            throw new DomainException('Say what needs correcting, or why this is declined.');
        }
        $comments = collect($componentComments)
            ->only(self::COMPONENTS)->map(fn ($c) => trim((string) $c))->filter()->all();

        if ($decision === Signoff::APPROVED) {
            $this->signing->assertPin($reviewer, $pin); // approving is a signature; returning or declining is not
        }

        $result = DB::transaction(function () use ($a, $reviewer, $decision, $remarks, $comments, $revision) {
            $a = $this->lock($a);
            $signoff = $this->assertReviewer($a, $reviewer);
            $this->assertRevision($a, $revision);
            if ($signoff->decision !== Signoff::PENDING) {
                throw new DomainException('You have already decided on this assessment.');
            }

            $signoff->update(['decision' => $decision, 'remarks' => $remarks ?: null, 'decided_at' => now()]);
            $meta = $comments ? ['comments' => $comments] : [];

            if ($decision === Signoff::RETURNED) {
                $a->update(['status' => Assessment::RETURNED]);
                $this->record($a, $reviewer, 'returned', $remarks, $meta);
            } elseif ($decision === Signoff::DECLINED) {
                $a->update(['status' => Assessment::DECLINED, 'decided_at' => now()]);
                $this->record($a, $reviewer, 'declined', $remarks, $meta);
            } else {
                $this->record($a, $reviewer, 'member_approved', $remarks ?: null, $meta);
                $this->signing->signApproval($a->fresh(), $reviewer);
                if (! $a->signoffs()->where('decision', '<>', Signoff::APPROVED)->exists()) {
                    $a->update([
                        'status'      => Assessment::APPROVED,
                        'decided_at'  => now(),
                        'signatories' => $this->approvedSignatories($a),
                    ]);
                    $this->record($a, null, 'approved');
                }
            }

            return $a->fresh(['signoffs', 'events']);
        });

        if ($result->status === Assessment::UNDER_REVIEW && $decision === Signoff::APPROVED) {
            $of   = $result->signoffs->count();
            $done = $result->signoffs->where('decision', Signoff::APPROVED)->count();
            $this->tellOwner($result, 'progress', "{$done} of {$of} reviewers have approved", null, [], false);
        }

        $action = ['approved' => 'iheat_approved', 'returned' => 'iheat_returned', 'declined' => 'iheat_declined'][$result->status] ?? null;
        if ($action) {
            AuditLogger::log([
                'action' => $action, 'auditable_type' => Assessment::class, 'auditable_id' => $result->id,
                'new_values' => ['reference' => $result->reference(), 'remarks' => $remarks ?: null],
            ]);
            $message = [
                'approved' => 'Approved by the committee · final '.$this->resultText($result->final_index, $result->category)
                    .($result->final_index !== $result->declared_index ? ' · you declared '.number_format((float) $result->declared_index, 2) : ''),
                'returned' => 'Returned for your corrections',
                'declined' => 'Declined by the committee',
            ][$result->status];
            $this->tellOwner($result, $result->status, $message, $remarks ?: null, ['comments' => $comments]);
        }

        return $result;
    }

    // ── Cycles ──────────────────────────────────────────────────────────────

    public function openCycle(User $by, string $name, string $opensOn, string $closesOn): Cycle
    {
        if (Cycle::where('status', Cycle::OPEN)->exists()) {
            throw new DomainException('A cycle is already open. Close it before opening another.');
        }
        if ($closesOn < $opensOn) {
            throw new DomainException('The cycle must close on or after the day it opens.');
        }
        $name = trim($name);
        if ($name === '') {
            throw new DomainException('Give the cycle a name.');
        }

        $rubric = Rubric::latestVersion();
        try {
            $this->scorer->validateWeights($rubric->data['weights']);
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }

        $cycle = Cycle::create([
            'name' => $name, 'opens_on' => $opensOn, 'closes_on' => $closesOn,
            'status' => Cycle::OPEN, 'rubric_id' => $rubric->id, 'created_by' => $by->id,
        ]);

        AuditLogger::log([
            'action' => 'iheat_cycle_opened', 'auditable_type' => Cycle::class, 'auditable_id' => $cycle->id,
            'new_values' => ['name' => $name, 'opens_on' => $opensOn, 'closes_on' => $closesOn, 'rubric_version' => $rubric->version],
        ]);

        return $cycle;
    }

    public function closeCycle(Cycle $cycle, User $by): void
    {
        $cycle->update(['status' => Cycle::CLOSED]);

        AuditLogger::log([
            'action' => 'iheat_cycle_closed', 'auditable_type' => Cycle::class, 'auditable_id' => $cycle->id,
            'new_values' => ['name' => $cycle->name],
        ]);
    }


    /**
     * Saves a NEW rubric version (the old one is never edited): new weights and, optionally, new wording for the
     * options of components A, C and D. Cycles opened afterwards use it; submitted assessments keep their snapshot.
     *
     * @param array<string,int|float|string> $weights  a–e whole-number percents totalling 100
     * @param array<string,list<array<string,mixed>>> $texts  component (a|c|d) => [{score, label?, description?, examples?, interpretation?}]
     */
    public function saveRubric(User $by, array $weights, array $texts = []): Rubric
    {
        try {
            $this->scorer->validateWeights($weights);
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }

        return DB::transaction(function () use ($by, $weights, $texts) {
            $latest = Rubric::query()->orderByDesc('version')->lockForUpdate()->firstOrFail();
            $data   = $latest->data;
            $data['weights'] = collect(['a', 'b', 'c', 'd', 'e'])->mapWithKeys(fn ($k) => [$k => (int) $weights[$k]])->all();

            foreach (['a', 'c', 'd'] as $component) {
                foreach ((array) ($texts[$component] ?? []) as $edit) {
                    foreach ($data[$component] as $i => $option) {
                        if ((int) ($edit['score'] ?? 0) !== $option['score']) {
                            continue;
                        }
                        foreach (['label', 'description', 'examples', 'interpretation'] as $field) {
                            if (array_key_exists($field, $option) && isset($edit[$field])) {
                                $value = trim((string) $edit[$field]);
                                if ($value === '' && in_array($field, ['label', 'description'], true)) {
                                    throw new DomainException('Every option needs a title and a description.');
                                }
                                $data[$component][$i][$field] = $value;
                            }
                        }
                    }
                }
            }

            $rubric = Rubric::create(['version' => $latest->version + 1, 'data' => $data, 'created_by' => $by->id]);

            AuditLogger::log([
                'action' => 'iheat_rubric_updated', 'auditable_type' => Rubric::class, 'auditable_id' => $rubric->id,
                'new_values' => ['version' => $rubric->version, 'weights' => $data['weights']],
            ]);

            return $rubric;
        });
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** The answers the committee's final scores are computed from: declared, overlaid with adjustments. */
    public function effectiveAnswers(Assessment $a): array
    {
        $answers = (array) $a->answers;
        foreach ((array) $a->adjustments as $component => $entry) {
            $answers[$component] = $entry['value'];
        }

        return $answers;
    }

    private function lock(Assessment $a): Assessment
    {
        return Assessment::with('cycle.rubric')->whereKey($a->id)->lockForUpdate()->firstOrFail();
    }

    private function assertRevision(Assessment $a, int $revision): void
    {
        if ($revision !== $a->revision) {
            throw new DomainException('This assessment changed while you were reviewing it. Please read it again before deciding.');
        }
    }

    /** The reviewers who actually approved (never the assessed employee), with their committee role. */
    private function approvedSignatories(Assessment $a): array
    {
        $roster = $this->committee->signatories()->keyBy('user_id');

        return $a->signoffs()->with('user:id,name,position')
            ->where('decision', Signoff::APPROVED)->where('user_id', '<>', $a->user_id)
            ->orderBy('decided_at')->orderBy('id')->get()
            ->map(fn (Signoff $s) => [
                'user_id'    => $s->user_id,
                'name'       => $roster[$s->user_id]['name'] ?? $s->user->name,
                'position'   => $roster[$s->user_id]['position'] ?? $s->user->position,
                'role'       => $roster[$s->user_id]['role'] ?? 'member',
                'decided_at' => $s->decided_at?->toIso8601String(),
            ])->values()->all();
    }

    private function assertOwnerCanEdit(Assessment $a, User $by, bool $allowSubmitted = false): void
    {
        if ($a->user_id !== $by->id) {
            throw new DomainException('You can only change your own assessment.');
        }
        if (! $a->isEditableByOwner() && ! ($allowSubmitted && $a->status === Assessment::SUBMITTED)) {
            throw new DomainException('This assessment cannot be edited in its current status.');
        }
        if (! $a->cycle->isOpen()) {
            throw new DomainException('This assessment cycle is closed.');
        }
    }

    /** The reviewer's pending/decided signoff while the assessment is open for review. */
    private function assertReviewer(Assessment $a, User $reviewer): Signoff
    {
        if ($a->status !== Assessment::UNDER_REVIEW) {
            throw new DomainException('This assessment is not open for review.');
        }
        $signoff = $a->signoffs()->where('user_id', $reviewer->id)->first();
        if (! $signoff) {
            throw new DomainException('You are not a reviewer of this assessment.');
        }

        return $signoff;
    }

    /** Active committee members except the employee being assessed. */
    private function reviewerIds(Assessment $a)
    {
        return $this->committee->roster()->pluck('user_id')->reject(fn ($id) => $id === $a->user_id)->values();
    }

    private function scoresOf(array $result): array
    {
        return collect($result)->only(['a', 'b', 'c', 'd', 'e', 'e_points'])->all();
    }

    /** Keep only known keys and plain values from an autosaved draft. */
    private function cleanAnswers(array $rubric, array $answers): array
    {
        $clean = [];
        foreach (['a', 'c', 'd'] as $key) {
            if (isset($answers[$key]) && is_numeric($answers[$key])) {
                $clean[$key] = (int) $answers[$key];
            }
        }
        $types = collect($rubric['b'])->pluck('key');
        $b = [];
        foreach ((array) ($answers['b'] ?? []) as $type => $level) {
            if ($types->contains($type) && is_numeric($level)) {
                $b[$type] = (int) $level;
            }
        }
        if ($b) {
            $clean['b'] = $b;
        }
        $clean['e'] = collect((array) ($answers['e'] ?? []))->filter(fn ($k) => is_string($k))->unique()->values()->all();

        return $clean;
    }

    private function record(Assessment $a, ?User $by, string $type, ?string $body = null, array $meta = []): Event
    {
        return $a->events()->create(['actor_id' => $by?->id, 'type' => $type, 'body' => $body, 'meta' => $meta ?: null]);
    }

    /** "3.15 (High Risk)" — the category is worked out from the index when it is not given. */
    private function resultText(string|float|null $index, ?string $category = null): string
    {
        $category ??= (float) $index > 3 ? 'High Risk' : 'Low Risk';

        return number_format((float) $index, 2).' ('.$category.')';
    }

    /**
     * Tells the assessment's owner: always the bell (and push), and an email for the milestones. The email is queued
     * after the change is committed, so a mail problem can never undo a decision.
     *
     * @param array<string,mixed> $context  extra facts for the email (changed component, per-component comments)
     */
    private function tellOwner(Assessment $a, string $stage, string $headline, ?string $remarks, array $context = [], bool $email = true): void
    {
        $this->notify(collect([$a->user_id]), $a, $headline, url('/iheat'), $remarks);

        if (! $email) {
            return;
        }

        try {
            \App\Jobs\IHeat\SendIHeatStatusEmail::dispatch($a->id, $stage, $headline, $remarks, $context);
        } catch (\Throwable $e) {
            logger()->warning('iHEAT status email could not be queued', ['assessment_id' => $a->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }
    }

    private function notify(iterable $userIds, Assessment $a, string $message, string $url, ?string $remarks = null): void
    {
        foreach (User::whereIn('id', collect($userIds)->all())->get() as $user) {
            NotificationService::notifyUser($user, 'iHEAT', $a->reference(), $message, $url, $remarks);
        }
    }
}
