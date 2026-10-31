<?php

namespace App\Services\Committee;

use App\Models\Committee;
use App\Models\CommitteeMeeting;
use App\Models\CommitteeMeetingAttendee;
use App\Models\CommitteeTask;
use App\Models\Issuance;

/** Read-only numbers for the committee Overview tab and the catalog stats strip. Set-based; no per-row queries. */
class CommitteeInsights
{
    public function forCommittee(Committee $committee): array
    {
        $taskCounts = CommitteeTask::where('committee_id', $committee->id)
            ->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
        $totalTasks = (int) $taskCounts->sum();
        $doneTasks  = (int) ($taskCounts['done'] ?? 0);
        $overdue    = CommitteeTask::where('committee_id', $committee->id)
            ->where('status', '<>', 'done')->whereNotNull('due_date')->whereDate('due_date', '<', now())->count();

        $heldIds = CommitteeMeeting::where('committee_id', $committee->id)->where('status', CommitteeMeeting::STATUS_HELD)->pluck('id');
        $att     = $heldIds->isEmpty() ? collect() : CommitteeMeetingAttendee::whereIn('committee_meeting_id', $heldIds)
            ->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
        $marked  = (int) (($att['present'] ?? 0) + ($att['absent'] ?? 0) + ($att['excused'] ?? 0));

        $nextMeeting = CommitteeMeeting::where('committee_id', $committee->id)->upcoming()->orderBy('scheduled_at')->first();
        $members     = $committee->members()->count() + ($committee->head_id && ! $committee->members()->where('users.id', $committee->head_id)->exists() ? 1 : 0);

        $issued = Issuance::where('issuer_committee_id', $committee->id)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');

        return [
            'members'        => $members,
            'max_members'    => $committee->max_members,
            'vacancies'      => $committee->max_members ? max(0, $committee->max_members - $members) : null,
            'tasks'          => ['total' => $totalTasks, 'done' => $doneTasks, 'overdue' => $overdue, 'by_status' => $taskCounts,
                                 'completion_rate' => $totalTasks ? round($doneTasks / $totalTasks * 100) : null],
            'meetings'       => [
                'held'            => $heldIds->count(),
                'scheduled'       => CommitteeMeeting::where('committee_id', $committee->id)->upcoming()->count(),
                'attendance_rate' => $marked ? round(($att['present'] ?? 0) / $marked * 100) : null,
                'next'            => $nextMeeting ? ['id' => $nextMeeting->id, 'title' => $nextMeeting->title, 'scheduled_at' => $nextMeeting->scheduled_at->toIso8601String()] : null,
            ],
            'documents'      => $committee->documents()->count(),
            'issuances'      => ['released' => (int) ($issued['released'] ?? 0), 'pending' => (int) ($issued['pending_approval'] ?? 0), 'drafts' => (int) ($issued['draft'] ?? 0)],
            'terms_expiring' => $committee->members()->wherePivotNotNull('term_ends_at')
                ->wherePivot('term_ends_at', '<=', now()->addDays(30)->toDateString())->count(),
        ];
    }
}
