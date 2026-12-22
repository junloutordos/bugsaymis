<?php

namespace App\Services\HR;

use App\Jobs\HR\SendHazardStatementEmail;
use App\Models\HR\HazardEmployeeStatement;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\HazardStatementMessage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Employee review of the Hazard Pay report, before it goes to the committee.
 * Each roster employee gets a frozen statement (their report row + day-by-day
 * basis); they confirm it or raise a concern, HR resolves concerns, and the
 * window closes into the committee submission.
 */
class HazardStatementService
{
    private const EVIDENCE_MAX_BYTES = 5 * 1024 * 1024;

    private const EVIDENCE_TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf',
    ];

    public function __construct(
        private HazardReportService $report,
        private HazardReviewService $reviews,
        private DtrSubmissionService $dtr,
    ) {}

    public function windowOpen(HazardPeriodReview $review): bool
    {
        return $review->status === HazardPeriodReview::EMPLOYEE_REVIEW && $review->employee_review_closed_at === null;
    }

    /** Snapshot a statement for every roster employee and open the feedback window. */
    public function publish(User $by, string $from, string $to, ?Carbon $deadline = null, string $basis = HazardPeriodReview::ACTUAL, ?string $cutOff = null): HazardPeriodReview
    {
        if ($this->reviews->isPeriodFrozen($from, $to, $basis)) {
            throw new DomainException('This period is already with the committee.');
        }

        $existing = HazardPeriodReview::forPeriod($from, $to, $basis)->first();
        if ($existing && $existing->statements()->exists()) {
            throw new DomainException('Statements for this period were already published.');
        }

        $cutOff   = $this->reviews->cutOffFor($from, $to, $basis, $cutOff);
        $sections = $this->report->generate($from, $to, withDaily: true, cutOff: $cutOff);
        $rows     = $sections['non_teaching']->concat($sections['teaching'])->values();
        if ($rows->isEmpty()) {
            throw new DomainException('There are no roster employees to send statements to.');
        }

        $deadline ??= $this->dtr->addWorkingDays(Carbon::today(), 3);

        $review = DB::transaction(function () use ($existing, $by, $from, $to, $rows, $deadline, $basis, $cutOff) {
            $review = $existing ?? new HazardPeriodReview(['period_from' => $from, 'period_to' => $to, 'basis' => $basis]);
            $review->fill([
                'cut_off_date'              => $cutOff,
                'status'                    => HazardPeriodReview::EMPLOYEE_REVIEW,
                'prepared_by'               => $by->id,
                'employee_review_opened_at' => now(),
                'feedback_deadline'         => $deadline->toDateString(),
                'employee_review_closed_at' => null,
            ])->save();

            foreach ($rows as $row) {
                $review->statements()->create([
                    'user_id'  => $row['user_id'],
                    'revision' => 1,
                    'status'   => HazardEmployeeStatement::SENT,
                    'snapshot' => $row + ['period_from' => $from, 'period_to' => $to],
                ]);
            }

            return $review;
        });

        AuditLogger::log([
            'action' => 'hazard_statements_published', 'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'new_values' => ['period' => "$from to $to", 'basis' => $basis, 'cut_off' => $cutOff, 'employees' => $rows->count(), 'deadline' => $deadline->toDateString()],
        ]);

        foreach ($review->statements()->with(['user', 'review'])->get() as $statement) {
            $this->notifyPublished($statement);
        }

        return $review->load('statements');
    }

    public function markViewed(HazardEmployeeStatement $statement, User $viewer, bool $isProxy): void
    {
        if ($isProxy || $viewer->id !== $statement->user_id) {
            return;
        }

        $updates = [];
        if ($statement->status === HazardEmployeeStatement::SENT) {
            $updates['status'] = HazardEmployeeStatement::VIEWED;
        }
        if ($statement->viewed_at === null) {
            $updates['viewed_at'] = now();
        }
        if ($updates) {
            $statement->update($updates);
        }
    }

    public function confirm(HazardEmployeeStatement $statement, User $by): HazardEmployeeStatement
    {
        $this->assertCanRespond($statement, $by);

        DB::transaction(function () use ($statement, $by) {
            $locked = HazardEmployeeStatement::lockForUpdate()->findOrFail($statement->id);
            if ($locked->status === HazardEmployeeStatement::CONFIRMED) {
                return;
            }
            if ($locked->status === HazardEmployeeStatement::CONCERN) {
                throw new DomainException('You have an open concern. HR will reply in the conversation below.');
            }
            $locked->update(['status' => HazardEmployeeStatement::CONFIRMED, 'responded_at' => now()]);
            $this->message($locked, $by, HazardStatementMessage::CONFIRM);
        });

        $statement->refresh();
        AuditLogger::log([
            'action' => 'hazard_statement_confirmed', 'auditable_type' => HazardEmployeeStatement::class, 'auditable_id' => $statement->id,
            'new_values' => ['revision' => $statement->revision],
        ]);

        return $statement;
    }

    /** @param  list<string>  $days  Y-m-d dates inside the period */
    public function raiseConcern(HazardEmployeeStatement $statement, User $by, string $body, array $days, ?string $evidenceDataUri = null): HazardEmployeeStatement
    {
        $this->assertCanRespond($statement, $by);

        $body = trim($body);
        if (mb_strlen($body) < 10) {
            throw new DomainException('Tell us what looks wrong (at least 10 characters).');
        }
        $days = $this->validDays($statement, $days);
        $evidence = $evidenceDataUri ? $this->decodeEvidence($evidenceDataUri) : null;

        $evidenceKey = null;
        if ($evidence) {
            $evidenceKey = "hazard/statements/{$statement->review_id}/{$statement->user_id}/".Str::uuid().'.'.$evidence['ext'];
            Storage::disk('s3')->put($evidenceKey, $evidence['bytes'], ['ContentType' => $evidence['mime']]);
        }

        $this->message($statement, $by, HazardStatementMessage::CONCERN, $body, ['days' => $days, 'evidence_key' => $evidenceKey]);
        $statement->update(['status' => HazardEmployeeStatement::CONCERN, 'responded_at' => now()]);

        AuditLogger::log([
            'action' => 'hazard_statement_concern', 'auditable_type' => HazardEmployeeStatement::class, 'auditable_id' => $statement->id,
            'new_values' => ['days' => $days, 'has_evidence' => (bool) $evidenceKey],
        ]);

        $this->notifyManagers($statement, 'Concern raised on a Hazard Pay statement');

        return $statement->refresh();
    }

    public function reply(HazardEmployeeStatement $statement, User $by, string $body): void
    {
        $body = trim($body);
        if (mb_strlen($body) < 2) {
            throw new DomainException('Write a message first.');
        }

        $this->message($statement, $by, HazardStatementMessage::REPLY, $body);

        $review = $statement->review()->first();
        if ($by->id === $statement->user_id) {
            $this->notifyManagers($statement, 'New reply on a Hazard Pay statement');
        } else {
            NotificationService::notifyUser(
                $statement->user ?? User::find($statement->user_id), 'Hazard Pay Feedback', $this->reference($review),
                'HR replied to your Hazard Pay concern', url('/my-hazard/'.$statement->id)
            );
        }
    }

    public function decide(HazardEmployeeStatement $statement, User $by, string $decision, string $body): HazardEmployeeStatement
    {
        if (! in_array($decision, [HazardStatementMessage::ACCEPTED, HazardStatementMessage::ADJUSTED, HazardStatementMessage::DECLINED], true)) {
            throw new DomainException('Unknown decision.');
        }
        if ($statement->status !== HazardEmployeeStatement::CONCERN) {
            throw new DomainException('There is no open concern on this statement.');
        }
        $body = trim($body);
        if (mb_strlen($body) < 5) {
            throw new DomainException('Explain the decision to the employee.');
        }

        $this->message($statement, $by, HazardStatementMessage::DECISION, $body, ['decision' => $decision]);
        $statement->update(['status' => HazardEmployeeStatement::RESOLVED]);

        AuditLogger::log([
            'action' => 'hazard_statement_decided', 'auditable_type' => HazardEmployeeStatement::class, 'auditable_id' => $statement->id,
            'new_values' => ['decision' => $decision],
        ]);

        NotificationService::notifyUser(
            $statement->user ?? User::find($statement->user_id), 'Hazard Pay Feedback', $this->reference($statement->review()->first()),
            'HR responded to your concern ('.$decision.')', url('/my-hazard/'.$statement->id)
        );

        return $statement->refresh();
    }

    /** Regenerate the listed employees' statements from the live report and send them again. */
    public function republish(HazardPeriodReview $review, User $by, array $userIds): int
    {
        if (! $this->windowOpen($review)) {
            throw new DomainException('The feedback window is closed; reopen it before republishing.');
        }

        $from = $review->period_from->toDateString();
        $to   = $review->period_to->toDateString();
        $sections = $this->report->generate($from, $to, withDaily: true, cutOff: $review->cut_off_date?->toDateString());
        $rows = $sections['non_teaching']->concat($sections['teaching'])->keyBy('user_id');

        $updated = collect();
        foreach ($review->statements()->whereIn('user_id', $userIds)->get() as $statement) {
            $row = $rows->get($statement->user_id);
            if (! $row) {
                continue;
            }
            $statement->update([
                'revision'     => $statement->revision + 1,
                'status'       => HazardEmployeeStatement::SENT,
                'snapshot'     => $row + ['period_from' => $from, 'period_to' => $to],
                'viewed_at'    => null,
                'responded_at' => null,
            ]);
            $updated->push($statement);
        }

        AuditLogger::log([
            'action' => 'hazard_statements_republished', 'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'new_values' => ['employees' => $updated->pluck('user_id')->all()],
        ]);

        foreach ($updated as $statement) {
            $this->notifyPublished($statement->load('user', 'review'));
        }

        return $updated->count();
    }

    /** @return array<string,int> status counts after closing */
    public function closeWindow(HazardPeriodReview $review, User $by, bool $force = false): array
    {
        if (! $this->windowOpen($review)) {
            throw new DomainException('The feedback window is not open.');
        }
        if (! $force && $review->statements()->where('status', HazardEmployeeStatement::CONCERN)->whereHas('user', fn ($q) => $q->where('status', 'active'))->exists()) {
            throw new DomainException('Some concerns are still unanswered. Resolve them first or close anyway.');
        }

        DB::transaction(function () use ($review) {
            $review->statements()
                ->whereIn('status', [HazardEmployeeStatement::SENT, HazardEmployeeStatement::VIEWED])
                ->update(['status' => HazardEmployeeStatement::NO_RESPONSE]);
            $review->update(['employee_review_closed_at' => now(), 'status' => HazardPeriodReview::DRAFT]);
        });

        $summary = $this->summary($review);
        AuditLogger::log([
            'action' => 'hazard_window_closed', 'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'new_values' => $summary + ['forced' => $force],
        ]);

        return $summary;
    }

    /** Move the deadline; also reopens a window that was closed, unless the committee already has the period. */
    public function extendWindow(HazardPeriodReview $review, User $by, Carbon $deadline): void
    {
        if ($review->isFrozen() || $review->status === HazardPeriodReview::UNDER_REVIEW) {
            throw new DomainException('The period is already with the committee.');
        }
        if ($deadline->lt(Carbon::today())) {
            throw new DomainException('The deadline cannot be in the past.');
        }

        DB::transaction(function () use ($review, $deadline) {
            if ($review->employee_review_closed_at !== null) {
                // Whoever was marked "No response" when the window closed gets another chance.
                $review->statements()->where('status', HazardEmployeeStatement::NO_RESPONSE)->whereNotNull('viewed_at')->update(['status' => HazardEmployeeStatement::VIEWED]);
                $review->statements()->where('status', HazardEmployeeStatement::NO_RESPONSE)->whereNull('viewed_at')->update(['status' => HazardEmployeeStatement::SENT]);
            }

            $review->update([
                'status'                    => HazardPeriodReview::EMPLOYEE_REVIEW,
                'employee_review_closed_at' => null,
                'feedback_deadline'         => $deadline->toDateString(),
            ]);
        });

        AuditLogger::log([
            'action' => 'hazard_window_extended', 'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'new_values' => ['deadline' => $deadline->toDateString()],
        ]);
    }

    /** Re-notify (in-app + email) everyone who has not responded yet. */
    public function remind(HazardPeriodReview $review, User $by): int
    {
        if (! $this->windowOpen($review)) {
            throw new DomainException('The feedback window is closed.');
        }

        $pending = $review->statements()->with('user')
            ->whereHas('user', fn ($q) => $q->where('status', 'active'))
            ->whereIn('status', [HazardEmployeeStatement::SENT, HazardEmployeeStatement::VIEWED])->get();

        foreach ($pending as $statement) {
            NotificationService::notifyUser(
                $statement->user, 'Hazard Pay Statement', $this->reference($review),
                'Reminder: please review your hazard pay statement by '.$review->feedback_deadline?->format('M j'),
                url('/my-hazard/'.$statement->id)
            );
            if (trim((string) $statement->user->email) !== '') {
                $statement->update(['email_status' => 'queued']);
                SendHazardStatementEmail::dispatch($statement->id, true);
            }
        }

        AuditLogger::log([
            'action' => 'hazard_statements_reminded', 'auditable_type' => HazardPeriodReview::class, 'auditable_id' => $review->id,
            'new_values' => ['count' => $pending->count()],
        ]);

        return $pending->count();
    }

    /**
     * Status counts for employees who are still active (someone who has left
     * since publishing is not "no response").
     *
     * @return array{total:int,sent:int,viewed:int,confirmed:int,concern:int,resolved:int,no_response:int}
     */
    public function summary(HazardPeriodReview $review): array
    {
        $counts = $review->statements()
            ->whereHas('user', fn ($q) => $q->where('status', 'active'))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $out = ['total' => (int) $counts->sum()];
        foreach (['sent', 'viewed', 'confirmed', 'concern', 'resolved', 'no_response'] as $k) {
            $out[$k] = (int) ($counts[$k] ?? 0);
        }

        return $out;
    }

    // ── internals ───────────────────────────────────────────────────────────

    private function assertCanRespond(HazardEmployeeStatement $statement, User $by): void
    {
        if ($statement->user_id !== $by->id) {
            throw new DomainException('Not your statement.');
        }
        if (! $this->windowOpen($statement->review()->first())) {
            throw new DomainException('The feedback window for this period is closed.');
        }
    }

    /** @return list<string> */
    private function validDays(HazardEmployeeStatement $statement, array $days): array
    {
        $from = $statement->snapshot['period_from'];
        $to   = $statement->snapshot['period_to'];

        $clean = collect($days)->map(function ($d) use ($from, $to) {
            try {
                $date = Carbon::createFromFormat('!Y-m-d', (string) $d);
            } catch (\Throwable) {
                $date = false;
            }
            if (! $date || $date->format('Y-m-d') !== (string) $d || $d < $from || $d > $to) {
                throw new DomainException('Pick days that fall inside the period.');
            }

            return (string) $d;
        })->unique()->sort()->values();

        if ($clean->isEmpty()) {
            throw new DomainException('Pick at least one day your concern is about.');
        }

        return $clean->all();
    }

    /**
     * The client-declared data-URI type is never trusted: the real type is
     * read from the decoded bytes and must be an allowed one.
     *
     * @return array{bytes: string, ext: string, mime: string}
     */
    private function decodeEvidence(string $dataUri): array
    {
        if (! preg_match('#^data:[\w/+.-]+;base64,(.+)$#s', $dataUri, $m)) {
            throw new DomainException('Evidence must be a JPG, PNG, WebP or PDF file.');
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || $bytes === '') {
            throw new DomainException('The evidence file could not be read.');
        }
        if (strlen($bytes) > self::EVIDENCE_MAX_BYTES) {
            throw new DomainException('Evidence must be 5 MB or smaller.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::EVIDENCE_TYPES[$mime])) {
            throw new DomainException('Evidence must be a JPG, PNG, WebP or PDF file.');
        }

        return ['bytes' => $bytes, 'ext' => self::EVIDENCE_TYPES[$mime], 'mime' => $mime];
    }

    private function message(HazardEmployeeStatement $statement, User $by, string $kind, ?string $body = null, array $extra = []): HazardStatementMessage
    {
        return $statement->messages()->create(array_merge([
            'revision'  => $statement->revision,
            'author_id' => $by->id,
            'kind'      => $kind,
            'body'      => $body,
        ], $extra));
    }

    private function reference(HazardPeriodReview $review): string
    {
        return $review->reference();
    }

    public function notifyPublished(HazardEmployeeStatement $statement): void
    {
        $user = $statement->user ?? User::find($statement->user_id);
        if (! $user) {
            return;
        }

        NotificationService::notifyUser(
            $user, 'Hazard Pay Statement', $this->reference($statement->review),
            'Your hazard pay computation is ready for your review',
            url('/my-hazard/'.$statement->id)
        );

        $this->queueEmail($statement, $user);
    }

    public function resendEmail(HazardEmployeeStatement $statement): void
    {
        $user = $statement->user ?? User::find($statement->user_id);
        if (! $user || trim((string) $user->email) === '') {
            throw new DomainException('This employee has no email address on file.');
        }

        $statement->update(['email_status' => 'queued', 'email_error' => null]);
        SendHazardStatementEmail::dispatch($statement->id, true);
    }

    private function queueEmail(HazardEmployeeStatement $statement, User $user): void
    {
        if (trim((string) $user->email) === '') {
            return;
        }

        $statement->update(['email_status' => 'queued']);
        SendHazardStatementEmail::dispatch($statement->id);
    }

    /** HR side: the period's preparer plus everyone holding hazard.manage. */
    private function managerIds(HazardPeriodReview $review): Collection
    {
        return User::where('status', 'active')
            ->whereHas('roles.permissions', fn ($q) => $q->where('name', 'hazard.manage'))
            ->pluck('id')
            ->push($review->prepared_by)->filter()->unique()->values();
    }

    private function notifyManagers(HazardEmployeeStatement $statement, string $message): void
    {
        $review = $statement->review()->first();
        foreach (User::whereIn('id', $this->managerIds($review))->get() as $manager) {
            NotificationService::notifyUser(
                $manager, 'Hazard Pay Feedback', $this->reference($review), $message,
                route('hazard.review', $review->routeQuery())
            );
        }
    }
}
