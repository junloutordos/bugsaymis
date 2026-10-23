<?php

namespace App\Services\ClassRecord;

use App\Mail\ClassRecord\WatNoticeMail;
use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

/** Bell + email notices for the WAT review chain. Bell for hand-offs, bell + email where someone must act. */
class WatNotifier
{
    public function label(WatReview $r): string
    {
        $section = Section::find($r->section_id, ['levelid', 'sectionname']);
        $name = $section ? "Grade {$section->levelid} {$section->sectionname}" : "Section #{$r->section_id}";

        return "WAT — {$name} — Week of ".Carbon::parse($r->week_start)->format('M d, Y');
    }

    public function weekUrl(WatReview $r): string
    {
        return route('class-records.wat.index', ['section' => $r->section_id, 'week' => Carbon::parse($r->week_start)->toDateString()]);
    }

    /** Who must act next on this review (empty for terminal / revision statuses). */
    public function nextApprovers(WatReview $r)
    {
        return match ($r->status) {
            WatReview::STATUS_COORDINATOR_REVIEWED => User::whereKey($r->acidaa_user_id)->get(),
            WatReview::STATUS_ACIDAA_REVIEWED => User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))
                ->where('status', '<>', 'inactive')->get(),
            default => collect(),
        };
    }

    public function handoff(WatReview $r): void
    {
        $by = $r->status === WatReview::STATUS_COORDINATOR_REVIEWED ? 'Reviewed by the Homeroom Coordinator — awaiting your review' : 'Reviewed by ACIDAA — awaiting your approval';
        foreach ($this->nextApprovers($r) as $user) {
            NotificationService::notifyUser($user, 'Weekly Assessment Tracker', $this->label($r), $by, route('approvals.inbox'));
        }
    }

    /** Coordinator asked the teachers to revise: bell + email, the revision window is now open. */
    public function revisionRequested(WatReview $r, User $coordinator, string $comment, iterable $teachers): void
    {
        foreach ($teachers as $teacher) {
            NotificationService::notifyUser(
                $teacher, 'Weekly Assessment Tracker', $this->label($r), 'Revisions requested by the Homeroom Coordinator',
                $this->weekUrl($r), $comment,
            );
            Mail::to($teacher)->queue(new WatNoticeMail(
                $teacher,
                'WAT — revisions requested by your Homeroom Coordinator',
                'Revisions requested on the Weekly Assessment Tracker',
                '<strong>'.e($coordinator->name).'</strong> commented on <strong>'.e($this->label($r)).'</strong>. '
                    .'You may change dates and update your entries until the coordinator marks the WAT reviewed.',
                ['Coordinator comment' => $comment, 'Week' => Carbon::parse($r->week_start)->format('F j, Y')],
                $this->weekUrl($r),
                'Open the Weekly Assessment Tracker',
                '#d97706',
            ));
        }
    }

    public function coordinatorReviewed(WatReview $r, User $coordinator, iterable $teachers): void
    {
        foreach ($teachers as $teacher) {
            NotificationService::notifyUser(
                $teacher, 'Weekly Assessment Tracker', $this->label($r), 'Reviewed and locked by '.$coordinator->name,
                $this->weekUrl($r), 'You can no longer add, remove or re-date this week\'s plotted assessments (you may still correct a title or max score).',
            );
        }
        $this->handoff($r);
    }

    /** A teacher corrected a title / max score in a signed week (bell only — nobody has to act). */
    public function editedAfterReview(WatReview $r, User $teacher, string $summary, iterable $recipients): void
    {
        foreach ($recipients as $user) {
            NotificationService::notifyUser(
                $user, 'Weekly Assessment Tracker', $this->label($r), 'Entry corrected by '.$teacher->name.' after review',
                $this->weekUrl($r), $summary,
            );
        }
    }

    public function approved(WatReview $r, iterable $recipients): void
    {
        foreach ($recipients as $user) {
            NotificationService::notifyUser($user, 'Weekly Assessment Tracker', $this->label($r), 'Approved by the CID Chief', $this->weekUrl($r));
        }
    }

    /** ACIDAA / CID Chief sent it back to the coordinator; teachers may edit again. */
    public function returned(WatReview $r, User $by, string $reason, iterable $recipients): void
    {
        foreach ($recipients as $user) {
            NotificationService::notifyUser(
                $user, 'Weekly Assessment Tracker', $this->label($r), 'Returned for revision by '.$by->name, $this->weekUrl($r), $reason,
            );
            Mail::to($user)->queue(new WatNoticeMail(
                $user,
                'WAT returned for revision',
                'Weekly Assessment Tracker returned',
                '<strong>'.e($by->name).'</strong> returned <strong>'.e($this->label($r)).'</strong> for revision. Teachers may edit the week again; the Homeroom Coordinator must review and sign it afresh.',
                ['Reason' => $reason, 'Week' => Carbon::parse($r->week_start)->format('F j, Y')],
                $this->weekUrl($r),
                'Open the Weekly Assessment Tracker',
                '#dc2626',
            ));
        }
    }

    /**
     * Reminder digest (bell + email). $items: [['label' => string, 'note' => string]].
     *
     * @param  array<int, array{label: string, note: string}>  $items
     */
    public function digest(User $user, array $items, string $headline, string $intro, string $url, bool $overdue): void
    {
        $n = count($items);
        $rows = [];
        foreach ($items as $i) {
            $rows[$i['label']] = $i['note'];
        }

        NotificationService::notifyUser(
            $user, 'Weekly Assessment Tracker', "{$n} WAT".($n === 1 ? '' : 's'),
            ($overdue ? 'OVERDUE — ' : '').$headline, $url,
        );
        Mail::to($user)->queue(new WatNoticeMail(
            $user,
            ($overdue ? 'Overdue: ' : '').$headline,
            $headline,
            $intro,
            $rows,
            $url,
            'Open now',
            $overdue ? '#dc2626' : '#6366f1',
        ));
    }
}
