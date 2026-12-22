<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IPCRV2\IpcrV2ReminderService;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\PerformanceManagement\CommitteeIpcrRatingService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What a row's assigned rater can do with it, and the confirmation of a row that does not apply. */
class RowRatingService
{
    public function __construct(
        private RowScoring $scoring,
        private RowRatingSettings $settings,
        private IpcrV2StudentEvalService $studentEval,
        private IpcrV2WorkflowService $workflow,
        private CommitteeIpcrRatingService $committees,
        private IPCRWorkflowService $chain,
    ) {}

    /** The columns this rater may tick as not applicable on this row. */
    public function tickable(Model $item): array
    {
        $columns = array_values(array_diff($this->scoring->columns($item), $item->plan_na_columns ?? $this->scoring->planOff($item)));

        // The student evaluation supplies Quality by itself; a result that has not arrived is pending, not N/A.
        return $this->isStudentEval($item) ? array_values(array_diff($columns, ['quality'])) : $columns;
    }

    /** The columns the rater has to score, given the columns they are ticking as not applicable. */
    public function toScore(Model $item, array $naColumns): array
    {
        $columns = array_diff($this->scoring->columns($item), $item->plan_na_columns ?? $this->scoring->planOff($item), $naColumns);

        return array_values($this->isStudentEval($item) ? array_diff($columns, ['quality']) : $columns);
    }

    /** @param array<string, int> $scores keyed "{column}_rating" */
    public function rate(User $user, Model $item, array $scores, array $naColumns = [], ?string $remarks = null): Model
    {
        $record = $this->locked($item, fn () => $this->saveRating($user, $item, $scores, $naColumns, $remarks));
        $this->noticeResolved($record);

        return $item;
    }

    private function saveRating(User $user, Model $item, array $scores, array $naColumns, ?string $remarks): IpcrV2Record
    {
        $this->assertRater($user, $item);
        if ($item->na_requested_by !== null) {
            throw ValidationException::withMessages(['na_columns' => 'This row is marked not applicable. Withdraw that first to score it.']);
        }

        $naColumns = array_values(array_unique($naColumns));
        if ($naColumns && ! $this->settings->allowNa()) {
            throw ValidationException::withMessages(['na_columns' => 'Marking not applicable is switched off.']);
        }
        if (array_diff($naColumns, $this->tickable($item))) {
            throw ValidationException::withMessages(['na_columns' => 'That column cannot be marked not applicable on this row.']);
        }
        $toScore = $this->toScore($item, $naColumns);
        if ($toScore === []) {
            throw ValidationException::withMessages(['na_columns' => 'Score at least one column, or mark the whole row not applicable.']);
        }

        $values = [];
        foreach ($this->scoring->columns($item) as $column) {
            if (in_array($column, $toScore, true)) {
                $score = (int) ($scores["{$column}_rating"] ?? 0);
                if ($score < 1 || $score > 5) {
                    throw ValidationException::withMessages(["{$column}_rating" => 'Give a score from 1 to 5.']);
                }
                $values["{$column}_rating"] = $score;
            } else {
                $values["{$column}_rating"] = null;
            }
        }

        $record = $item->ipcr;
        $old = $item->only([...array_keys($values), 'na_columns', 'row_average']);
        $item->fill($values + [
            'na_columns' => $naColumns,
            'na_columns_by_id' => $naColumns ? $user->id : null,
            'rated_by_id' => $user->id,
            'rated_at' => now(),
        ]);
        if ($remarks !== null) {
            $item->remarks = $remarks;
        }
        if ($this->isCommitteeRow($item)) {
            // The committee screens read these, wherever the rating was entered.
            $item->fill(['chair_rated_by' => $user->id, 'chair_rated_at' => now(), 'chair_remarks' => $remarks ?? $item->chair_remarks]);
        }
        $item->row_average = $this->scoring->average($item);
        $item->save();

        $this->audit('ipcr.row.rated', $item, $old, $item->only([...array_keys($values), 'na_columns', 'row_average']));

        return $record;
    }

    public function requestNa(User $user, Model $item, string $reason): void
    {
        $record = $this->locked($item, function () use ($user, $item, $reason) {
            $record = $this->assertRater($user, $item);
            if (! $this->settings->allowNa()) {
                throw ValidationException::withMessages(['reason' => 'Marking not applicable is switched off.']);
            }

            $old = $item->only(['na_requested_by', 'na_reason', 'na_confirmed_by', 'na_confirmed_at']);
            $item->update(['na_requested_by' => $user->id, 'na_reason' => $reason, 'na_confirmed_by' => null, 'na_confirmed_at' => null]);
            $this->audit('ipcr.row.na_requested', $item, $old, ['reason' => $reason]);

            return $record;
        });
        app(RatingNotices::class)->needsConfirmation($record);
        $this->noticeResolved($record);
    }

    public function withdrawNa(User $user, Model $item): void
    {
        $record = $this->locked($item, function () use ($user, $item) {
            $record = $this->assertRater($user, $item);

            $old = $item->only(['na_requested_by', 'na_reason', 'na_confirmed_by', 'na_confirmed_at']);
            $item->fill(['na_requested_by' => null, 'na_reason' => null, 'na_confirmed_by' => null, 'na_confirmed_at' => null]);
            $item->row_average = $this->scoring->average($item);
            $item->save();
            $this->audit('ipcr.row.na_withdrawn', $item, $old, null);

            return $record;
        });
        $this->noticeResolved($record);
    }

    public function canConfirmNa(User $user, IpcrV2Record $record): bool
    {
        return $user->id !== $record->user_id && $this->workflow->canEndorse($user, $record);
    }

    public function confirmNa(User $user, Model $item): void
    {
        $record = $this->locked($item, function () use ($user, $item) {
            $record = $this->assertRatingOpen($item);
            abort_unless($this->canConfirmNa($user, $record), 403, "Only this employee's Division Chief or the Campus Director can confirm this.");
            abort_if($item->na_requested_by === null, 422, 'This row has not been marked not applicable.');

            $item->update(['na_confirmed_by' => $user->id, 'na_confirmed_at' => now(), 'row_average' => null]);
            $this->audit('ipcr.row.na_confirmed', $item, null, ['reason' => $item->na_reason]);

            return $record;
        });
        $this->noticeResolved($record);
    }

    /** The primary supervisor or an Administrator moves rows between raters; never on their own IPCR. */
    public function canReassign(User $user, IpcrV2Record $record): bool
    {
        $record->loadMissing('user');

        return $user->id !== $record->user_id && $record->user
            && ($user->isSuperAdmin() || $this->chain->immediateSupervisorFor($record->user)?->id === $user->id);
    }

    /** Whether a row still waits for its rater, so it may move to another. */
    public function isWaiting(Model $item): bool
    {
        $state = $this->scoring->state($item);

        return $state !== 'not_applicable' && ($state !== 'rated' || $item->rater_id === null);
    }

    public function reassign(User $user, Model $item, User $newRater, string $reason): void
    {
        $record = $this->locked($item, fn () => $this->moveRow($user, $item, $newRater, $reason));

        app(RatingNotices::class)->rowReassigned($record, $newRater);
        // The notice above is today's word to them; the automatic reminder starts counting from it.
        app(IpcrV2ReminderService::class)->noteTold($record, $newRater);
        $this->noticeResolved($record);
    }

    private function moveRow(User $user, Model $item, User $newRater, string $reason): IpcrV2Record
    {
        $record = $this->assertRatingOpen($item);
        abort_unless($this->canReassign($user, $record), 403, "Only this employee's primary supervisor or an Administrator can reassign a row.");

        $problem = match (true) {
            ! $this->isWaiting($item) => 'This row is already rated.',
            $newRater->id === $record->user_id => 'Nobody rates their own row.',
            $newRater->status === 'inactive' => 'That account is not active.',
            ! $newRater->isEmployeeAccount() => 'Only an employee can rate a row.',
            $newRater->id === $item->rater_id => 'They are already the rater of this row.',
            default => null,
        };
        if ($problem) {
            throw ValidationException::withMessages(['user_id' => $problem]);
        }

        $old = $item->only(['rater_id', 'rater_reason']);
        // Anything half done belongs to the previous rater.
        $item->clearRating();
        $item->remarks = null;
        // Only committee-capable rows have the chair's remarks column.
        if ($item instanceof \App\Models\IPCRV2\IpcrV2SupportItem) {
            $item->chair_remarks = null;
        }
        $item->rater_id = $newRater->id;
        $item->rater_reason = "Reassigned by {$user->name}";
        $item->save();

        $this->audit('ipcr.row.reassigned', $item, $old, ['rater_id' => $newRater->id, 'reason' => $reason]);

        return $record;
    }

    /**
     * Tells the Division Chief once when every row on a submitted IPCR is resolved, however it got there; a row that
     * reopens arms the notice again.
     */
    public function noticeResolved(IpcrV2Record $record): void
    {
        if (! $record->usesRowRaters() || $record->status !== IpcrV2WorkflowService::STATUS_FOR_RATING) {
            return;
        }
        $mine = IpcrV2Record::whereKey($record->id);
        if ($this->openRows($record)->isNotEmpty()) {
            $mine->update(['rows_resolved_notified_at' => null]);

            return;
        }
        $hasRows = $record->coreItems()->exists() || $record->supportItems()->exists();
        // Claimed in one statement, so two raters finishing together send one notice.
        if ($hasRows && $mine->whereNull('rows_resolved_notified_at')->update(['rows_resolved_notified_at' => now()])) {
            app(RatingNotices::class)->allResolved($record);
        }
    }

    /** For rows that resolve with no rating action, such as a student evaluation result arriving. */
    public function noticeAllResolved(): void
    {
        IpcrV2Record::where('rating_rules_version', 2)->where('status', IpcrV2WorkflowService::STATUS_FOR_RATING)->get()
            ->each(fn (IpcrV2Record $record) => $this->noticeResolved($record));
    }

    /** Rows that still need something: a rater, a score or a confirmation. */
    public function openRows(IpcrV2Record $record): \Illuminate\Support\Collection
    {
        return collect($record->coreItems()->get())->concat($record->supportItems()->get())
            ->filter(function (Model $item) use ($record) {
                $item->setRelation('ipcr', $record);
                $state = $this->scoring->state($item);

                return $state !== 'not_applicable' && ($state !== 'rated' || $item->rater_id === null);
            })
            ->values();
    }

    /**
     * One action at a time per IPCR: rating, N/A, reassigning and status changes all lock the same record, and the
     * row is read again inside the lock so nothing acts on what it looked like a moment ago.
     */
    private function locked(Model $item, callable $act): mixed
    {
        return DB::transaction(function () use ($item, $act) {
            IpcrV2Record::whereKey($item->ipcr_v2_id)->lockForUpdate()->firstOrFail();
            $item->refresh();

            return $act();
        });
    }

    public function assertRater(User $user, Model $item): IpcrV2Record
    {
        $record = $this->assertRatingOpen($item);
        abort_unless(
            $item->rater_id !== null && $item->rater_id === $user->id && $record->user_id !== $user->id,
            403,
            'You are not the rater of this row.'
        );

        return $record;
    }

    private function assertRatingOpen(Model $item): IpcrV2Record
    {
        $record = $item->ipcr()->firstOrFail();
        abort_unless(
            $record->usesRowRaters() && $record->status === IpcrV2WorkflowService::STATUS_FOR_RATING,
            403,
            'This IPCR is not open for rating.'
        );
        $this->workflow->assertMutable($record);
        $item->setRelation('ipcr', $record);

        return $record;
    }

    private function isStudentEval(Model $item): bool
    {
        return $item instanceof \App\Models\IPCRV2\IpcrV2CoreItem && $this->studentEval->isStudentEvalRow($item);
    }

    private function isCommitteeRow(Model $item): bool
    {
        return $item instanceof \App\Models\IPCRV2\IpcrV2SupportItem && $this->committees->isCommitteeSourced($item);
    }

    private function audit(string $action, Model $item, ?array $old, ?array $new): void
    {
        AuditLogger::log([
            'action' => $action,
            'auditable_type' => $item::class,
            'auditable_id' => $item->getKey(),
            'old_values' => $old,
            'new_values' => $new,
        ]);
    }
}
