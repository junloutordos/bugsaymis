<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\HazardEmployeeStatement;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\HazardStatementMessage;
use App\Services\HR\HazardAccess;
use App\Services\HR\HazardReviewService;
use App\Services\HR\HazardStatementService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** HR side of the employee review: feedback board, publish, resolve, republish, close the window. */
class HazardFeedbackController extends Controller
{
    private const STATUS_ORDER = ['concern' => 0, 'sent' => 1, 'viewed' => 2, 'resolved' => 3, 'no_response' => 4, 'confirmed' => 5];

    public function __construct(private HazardStatementService $statements, private HazardAccess $access) {}

    public function index(Request $request)
    {
        [$from, $to] = $this->range($request);
        $basis  = $this->basis($request);
        $review = HazardPeriodReview::forPeriod($from, $to, $basis)->first();

        $rows = collect();
        if ($review) {
            $rows = $review->statements()->with('user:id,name,position,email')->get()
                ->map(fn (HazardEmployeeStatement $s) => [
                    'id'            => $s->id,
                    'user_id'       => $s->user_id,
                    'name'          => $s->user?->name,
                    'position'      => $s->user?->position,
                    'status'        => $s->status,
                    'revision'      => $s->revision,
                    'exposure_days' => (float) ($s->snapshot['low_days'] ?? $s->snapshot['high_days'] ?? 0),
                    'rate'          => $s->snapshot['rate'] ?? 0,
                    'email_status'  => $s->email_status,
                    'email_error'   => $s->email_error,
                    'has_email'     => trim((string) $s->user?->email) !== '',
                    'responded_at'  => $s->responded_at?->toIso8601String(),
                    'viewed_at'     => $s->viewed_at?->toIso8601String(),
                ])
                ->sortBy(fn ($r) => (self::STATUS_ORDER[$r['status']] ?? 9).'|'.$r['name'])->values();
        }

        $status = $request->input('status');
        $filtered = $status ? $rows->where('status', $status)->values() : $rows;

        return Inertia::render('Hazard/Feedback', [
            'date_from'  => $from,
            'date_to'    => $to,
            'basis'      => $basis,
            'cut_off'    => app(HazardReviewService::class)->cutOffFor($from, $to, $basis, $request->input('cut_off')),
            'can_manage' => $this->access->canManage(Auth::user()),
            'can_link'   => $this->access->canLinkCommittee(Auth::user()),
            'can_reopen' => $this->access->canReopen(Auth::user()),
            'review'     => $review ? [
                'id'          => $review->id,
                'status'      => $review->status,
                'deadline'    => $review->feedback_deadline?->toDateString(),
                'window_open' => $this->statements->windowOpen($review),
                'closed_at'   => $review->employee_review_closed_at?->toIso8601String(),
                'published'   => $rows->isNotEmpty(),
                'frozen'      => $review->isFrozen() || $review->status === HazardPeriodReview::UNDER_REVIEW,
            ] : null,
            'summary'    => $review ? $this->statements->summary($review) : null,
            'filter'     => $status,
            'statements' => $filtered,
            'selected'   => $this->selected($review, $request->integer('statement')),
        ]);
    }

    public function publish(Request $request)
    {
        $data = $request->validate([
            'period_from' => 'required|date', 'period_to' => 'required|date|after_or_equal:period_from',
            'deadline'    => 'nullable|date|after_or_equal:today',
            'cut_off'     => 'nullable|date',
        ]);
        $basis  = $this->basis($request);
        $cutOff = $data['cut_off'] ?? null;

        return $this->run(fn () => $this->statements->publish(
            Auth::user(), $data['period_from'], $data['period_to'], isset($data['deadline']) ? Carbon::parse($data['deadline']) : null, $basis, $cutOff
        ), 'Statements sent to employees. They were notified in-app and by email.');
    }

    public function close(Request $request, HazardPeriodReview $review)
    {
        return $this->run(
            fn () => $this->statements->closeWindow($review, Auth::user(), $request->boolean('force')),
            'Employee review closed. You can now submit the period to the committee.'
        );
    }

    public function extend(Request $request, HazardPeriodReview $review)
    {
        $data = $request->validate(['deadline' => 'required|date']);

        return $this->run(fn () => $this->statements->extendWindow($review, Auth::user(), Carbon::parse($data['deadline'])), 'Deadline updated.');
    }

    public function remind(HazardPeriodReview $review)
    {
        $count = 0;

        return $this->run(function () use ($review, &$count) {
            $count = $this->statements->remind($review, Auth::user());
        }, 'Reminder sent to everyone who has not responded.');
    }

    public function republish(Request $request, HazardPeriodReview $review)
    {
        $data = $request->validate(['user_ids' => 'required|array|min:1', 'user_ids.*' => 'integer']);

        return $this->run(fn () => $this->statements->republish($review, Auth::user(), $data['user_ids']), 'Revised statements sent.');
    }

    public function decide(Request $request, HazardEmployeeStatement $statement)
    {
        $data = $request->validate(['decision' => 'required|in:accepted,adjusted,declined', 'body' => 'required|string|max:2000']);

        return $this->run(fn () => $this->statements->decide($statement, Auth::user(), $data['decision'], $data['body']), 'Your decision was sent to the employee.');
    }

    public function reply(Request $request, HazardEmployeeStatement $statement)
    {
        $data = $request->validate(['body' => 'required|string|max:2000']);

        return $this->run(fn () => $this->statements->reply($statement, Auth::user(), $data['body']), 'Reply sent.');
    }

    public function resend(HazardEmployeeStatement $statement)
    {
        return $this->run(fn () => $this->statements->resendEmail($statement), 'Email queued.');
    }

    private function basis(Request $request): string
    {
        return $request->input('basis') === HazardPeriodReview::ADVANCE ? HazardPeriodReview::ADVANCE : HazardPeriodReview::ACTUAL;
    }

    private function selected(?HazardPeriodReview $review, int $id): ?array
    {
        if (! $review || ! $id) {
            return null;
        }
        $s = $review->statements()->with(['user:id,name,position', 'messages.author:id,name'])->find($id);
        if (! $s) {
            return null;
        }

        return [
            'id'       => $s->id,
            'user_id'  => $s->user_id,
            'name'     => $s->user?->name,
            'position' => $s->user?->position,
            'status'   => $s->status,
            'revision' => $s->revision,
            'row'      => collect($s->snapshot)->except('daily')->all(),
            'messages' => $s->messages->map(fn (HazardStatementMessage $m) => [
                'id' => $m->id, 'revision' => $m->revision, 'kind' => $m->kind, 'body' => $m->body, 'days' => $m->days,
                'decision' => $m->decision, 'has_evidence' => $m->evidence_key !== null,
                'author' => $m->author?->name, 'mine' => $m->author_id === Auth::id(), 'at' => $m->created_at?->toIso8601String(),
            ])->values(),
        ];
    }

    private function run(\Closure $action, string $success)
    {
        try {
            $action();
        } catch (DomainException $e) {
            return back()->withErrors(['_error' => $e->getMessage()]);
        }

        return back()->with('success', $success);
    }

    private function range(Request $request): array
    {
        if ($request->filled('date_from') && $request->filled('date_to')) {
            return [$request->input('date_from'), $request->input('date_to')];
        }
        $month = (string) $request->input('month', now()->format('Y-m'));
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : now()->format('Y-m');

        return ["$month-01", Carbon::parse("$month-01")->endOfMonth()->toDateString()];
    }
}
