<?php

namespace App\Services\HR;

use App\Models\HR\HazardPeriodReview;
use App\Models\HR\HazardReviewSignoff;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Period review & endorsement of the Hazard Report by the Hazard Allowance
 * Committee. Submitting snapshots the report; while the period is under
 * review or endorsed everyone sees that snapshot, so what members endorse
 * is exactly what is printed.
 */
class HazardReviewService
{
    public function __construct(
        private HazardReportService $report,
        private HazardCommitteeService $committee,
    ) {}

    public function find(string $from, string $to, string $basis = HazardPeriodReview::ACTUAL): ?HazardPeriodReview
    {
        return HazardPeriodReview::with(['signoffs.user:id,name,position', 'preparer:id,name'])
            ->forPeriod($from, $to, $basis)->first();
    }

    /**
     * Cut-off of an advance computation (null for actual). Once statements went out or the
     * committee holds the period, the stored date wins over the requested one.
     */
    public function cutOffFor(string $from, string $to, string $basis, ?string $requested = null): ?string
    {
        if ($basis !== HazardPeriodReview::ADVANCE) {
            return null;
        }

        $review = HazardPeriodReview::forPeriod($from, $to, $basis)->first();
        $stored = $review?->cut_off_date?->toDateString();
        if ($stored && ($review->isFrozen() || $review->statements()->exists())) {
            return $stored;
        }

        return $requested && preg_match('/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $requested)
            ? $this->report->clampCutOff($requested, $from, $to)
            : ($stored ?? $this->report->defaultCutOff($from, $to));
    }

    /** Frozen while the committee is reviewing it or has endorsed it. */
    public function isPeriodFrozen(string $from, string $to, string $basis = HazardPeriodReview::ACTUAL): bool
    {
        return HazardPeriodReview::forPeriod($from, $to, $basis)
            ->whereIn('status', [HazardPeriodReview::UNDER_REVIEW, HazardPeriodReview::ENDORSED])->exists();
    }

    /**
     * The report for a period: the stored snapshot when the period is frozen,
     * otherwise generated live.
     *
     * @return array{non_teaching: Collection, teaching: Collection}
     */
    public function sections(string $from, string $to, bool $withDaily = false, string $basis = HazardPeriodReview::ACTUAL, ?string $cutOff = null): array
    {
        $review = HazardPeriodReview::forPeriod($from, $to, $basis)->first();

        if ($review?->isFrozen() && isset($review->snapshot['sections'])) {
            return [
                'non_teaching' => collect($review->snapshot['sections']['non_teaching'] ?? []),
                'teaching'     => collect($review->snapshot['sections']['teaching'] ?? []),
            ];
        }

        return $this->report->generate($from, $to, $withDaily, $this->cutOffFor($from, $to, $basis, $cutOff));
    }

    /** Signatories printed on the PDF: as endorsed when frozen, otherwise live. */
    public function signatories(string $from, string $to, string $basis = HazardPeriodReview::ACTUAL): Collection
    {
        $review = HazardPeriodReview::forPeriod($from, $to, $basis)->first();

        if ($review?->isFrozen() && isset($review->snapshot['signatories'])) {
            return collect($review->snapshot['signatories']);
        }

        return $this->committee->signatories();
    }

    public function submit(User $by, string $from, string $to, string $basis = HazardPeriodReview::ACTUAL, ?string $cutOff = null): HazardPeriodReview
    {
        $open = HazardPeriodReview::forPeriod($from, $to, $basis)
            ->where('status', HazardPeriodReview::EMPLOYEE_REVIEW)->first();
        if ($open) {
            throw new DomainException('Close the employee review window before submitting to the committee.');
        }

        if (! $this->committee->isLinked() || $this->committee->isRevoked()) {
            throw new DomainException('Link an active Hazard Allowance Committee before submitting a period for review.');
        }
        $roster = $this->committee->roster();
        if ($roster->isEmpty()) {
            throw new DomainException('The linked committee has no active members to review the report.');
        }

        $existing = HazardPeriodReview::forPeriod($from, $to, $basis)->first();
        if ($existing && in_array($existing->status, [HazardPeriodReview::UNDER_REVIEW, HazardPeriodReview::ENDORSED], true)) {
            throw new DomainException('This period is already '.str_replace('_', ' ', $existing->status).'.');
        }

        $cutOff   = $this->cutOffFor($from, $to, $basis, $cutOff);
        $sections = $this->report->generate($from, $to, withDaily: true, cutOff: $cutOff);
        $feedback = $existing && $existing->statements()->exists() ? app(HazardStatementService::class)->summary($existing) : null;

        $review = DB::transaction(function () use ($existing, $by, $from, $to, $sections, $roster, $feedback, $basis, $cutOff) {
            $review = $existing ?? new HazardPeriodReview(['period_from' => $from, 'period_to' => $to, 'basis' => $basis]);
            $review->fill([
                'cut_off_date' => $cutOff,
                'status'       => HazardPeriodReview::UNDER_REVIEW,
                'prepared_by'  => $by->id,
                'submitted_at' => now(),
                'endorsed_at'  => null,
                'snapshot_at'  => now(),
                'snapshot'     => [
                    'sections'    => ['non_teaching' => $sections['non_teaching']->all(), 'teaching' => $sections['teaching']->all()],
                    'signatories' => $this->committee->signatories()->all(),
                    'feedback'    => $feedback,
                ],
            ])->save();

            $review->signoffs()->delete();
            foreach ($roster as $member) {
                $review->signoffs()->create(['user_id' => $member['user_id'], 'decision' => HazardReviewSignoff::PENDING]);
            }

            return $review;
        });

        AuditLogger::log([
            'action' => 'hazard_review_submitted', 'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'new_values' => ['period' => "$from to $to", 'basis' => $basis, 'cut_off' => $cutOff, 'members' => $roster->pluck('name')->all()],
        ]);

        $this->notify($roster->pluck('user_id')->reject(fn ($id) => $id === $by->id), $review, 'For your endorsement');

        return $review->load('signoffs.user:id,name,position');
    }

    public function decide(HazardPeriodReview $review, User $user, string $decision, ?string $remarks): HazardPeriodReview
    {
        if ($review->status !== HazardPeriodReview::UNDER_REVIEW) {
            throw new DomainException('This period is not open for endorsement.');
        }
        if (! in_array($decision, [HazardReviewSignoff::ENDORSED, HazardReviewSignoff::RETURNED], true)) {
            throw new DomainException('Unknown decision.');
        }
        $remarks = trim((string) $remarks);
        if ($decision === HazardReviewSignoff::RETURNED && mb_strlen($remarks) < 5) {
            throw new DomainException('Say what needs correcting when returning a period.');
        }

        $signoff = $review->signoffs()->where('user_id', $user->id)->first();
        if (! $signoff) {
            throw new DomainException('You are not a reviewer of this period.');
        }
        if ($signoff->decision !== HazardReviewSignoff::PENDING) {
            throw new DomainException('You have already decided on this period.');
        }

        DB::transaction(function () use ($review, $signoff, $decision, $remarks) {
            $signoff->update(['decision' => $decision, 'remarks' => $remarks ?: null, 'decided_at' => now()]);

            if ($decision === HazardReviewSignoff::RETURNED) {
                $review->update(['status' => HazardPeriodReview::RETURNED]);
            } elseif (! $review->signoffs()->where('decision', '<>', HazardReviewSignoff::ENDORSED)->exists()) {
                $review->update(['status' => HazardPeriodReview::ENDORSED, 'endorsed_at' => now()]);
            }
        });

        $review->refresh();
        $period = $review->period_from->toDateString().' to '.$review->period_to->toDateString();

        AuditLogger::log([
            'action'         => $decision === HazardReviewSignoff::ENDORSED ? 'hazard_review_endorsed' : 'hazard_review_returned',
            'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'new_values'     => ['period' => $period, 'remarks' => $remarks ?: null, 'status' => $review->status],
        ]);

        if ($review->status === HazardPeriodReview::ENDORSED) {
            $this->notify($review->signoffs()->pluck('user_id')->push($review->prepared_by)->filter()->unique()->reject(fn ($id) => $id === $user->id), $review, 'Endorsed by the committee');
        } elseif ($review->status === HazardPeriodReview::RETURNED) {
            $this->notify($review->signoffs()->pluck('user_id')->push($review->prepared_by)->filter()->unique()->reject(fn ($id) => $id === $user->id), $review, 'Returned for correction');
        }

        return $review->load('signoffs.user:id,name,position');
    }

    /** Chair / HR: take an under-review or endorsed period back to draft. Sign-offs are cleared (kept in the audit trail). */
    public function reopen(HazardPeriodReview $review, User $by, string $reason): HazardPeriodReview
    {
        if (! in_array($review->status, [HazardPeriodReview::UNDER_REVIEW, HazardPeriodReview::ENDORSED, HazardPeriodReview::RETURNED], true)) {
            throw new DomainException('This period is already a draft.');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new DomainException('Give a reason for reopening the period.');
        }

        $previous = $review->signoffs()->with('user:id,name')->get()
            ->map(fn ($s) => ['name' => $s->user?->name, 'decision' => $s->decision, 'remarks' => $s->remarks])->all();
        $before = $review->status;

        DB::transaction(function () use ($review) {
            $review->signoffs()->delete();
            $review->update(['status' => HazardPeriodReview::DRAFT, 'endorsed_at' => null, 'submitted_at' => null, 'snapshot' => null, 'snapshot_at' => null]);
        });

        AuditLogger::log([
            'action' => 'hazard_review_reopened', 'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'old_values' => ['status' => $before, 'signoffs' => $previous],
            'new_values' => ['status' => HazardPeriodReview::DRAFT, 'reason' => trim($reason)],
        ]);

        $this->notify($this->committee->roster()->pluck('user_id')->reject(fn ($id) => $id === $by->id), $review, 'Reopened for changes');

        return $review->refresh()->load('signoffs.user:id,name,position');
    }

    /** All reviews, newest period first — the Review page history. */
    public function history(): Collection
    {
        return HazardPeriodReview::with(['signoffs', 'preparer:id,name'])
            ->orderByDesc('period_from')->get()
            ->map(fn (HazardPeriodReview $r) => [
                'id'          => $r->id,
                'period_from' => $r->period_from->toDateString(),
                'period_to'   => $r->period_to->toDateString(),
                'basis'       => $r->basis,
                'status'      => $r->status,
                'prepared_by' => $r->preparer?->name,
                'submitted_at' => $r->submitted_at?->toIso8601String(),
                'endorsed_at' => $r->endorsed_at?->toIso8601String(),
                'endorsed'    => $r->signoffs->where('decision', HazardReviewSignoff::ENDORSED)->count(),
                'total'       => $r->signoffs->count(),
            ]);
    }

    private function notify(iterable $userIds, HazardPeriodReview $review, string $message): void
    {
        $reference = $review->reference();

        foreach (User::whereIn('id', collect($userIds)->all())->get() as $user) {
            NotificationService::notifyUser(
                $user, 'Hazard Pay', $reference, $message,
                route('hazard.review', $review->routeQuery())
            );
        }
    }
}
