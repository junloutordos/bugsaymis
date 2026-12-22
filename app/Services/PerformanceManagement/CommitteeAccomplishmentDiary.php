<?php

namespace App\Services\PerformanceManagement;

use App\Models\Accomplishment;
use App\Models\AccomplishmentPhoto;
use App\Models\CommitteeTaskUpdate;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\User;

/**
 * Copies a member's committee board accomplishment post into their private My Accomplishments diary (one entry per
 * post, idempotent), linked to their committee support item when that is unambiguous. It never touches the IPCR:
 * the member chooses what to pull into it.
 */
class CommitteeAccomplishmentDiary
{
    public function __construct(private readonly CommitteeIpcrRatingService $rating) {}

    public function import(User $user, CommitteeTaskUpdate $update): Accomplishment
    {
        $update->loadMissing('task.committee');

        $existing = Accomplishment::where('user_id', $user->id)->where('committee_task_update_id', $update->id)->first();
        if ($existing) {
            return $existing;
        }

        $supportItemId = null;
        $term = AcademicTerm::where('is_current', true)->first();
        $assignment = $term ? FacultyCommitteeAssignment::where('user_id', $user->id)
            ->where('committee_id', $update->task?->committee_id)->where('academic_term_id', $term->id)->where('status', 'active')->first() : null;
        if ($assignment) {
            $items = $this->rating->resolveSupportItems($assignment);
            $supportItemId = $items->count() === 1 ? $items->first()->id : null;
            // Once the IPCR is being rated or is closed, the entry is kept but not added to its evidence.
            $record = $supportItemId ? $items->first()->ipcr()->with('period')->first() : null;
            if ($record && ($record->entriesLocked() || ! $record->isMutable())) {
                $supportItemId = null;
            }
        }

        $entry = Accomplishment::create([
            'user_id'                  => $user->id,
            'accomplishment_date'      => $update->created_at->toDateString(),
            'description'              => trim('[' . ($update->task?->committee?->name ?? 'Committee') . ' — ' . ($update->task?->title ?? 'Task') . '] ' . $update->body),
            'committee_task_update_id' => $update->id,
            'ipcr_v2_support_item_id'  => $supportItemId,
        ]);

        if ($update->mov_link) {
            AccomplishmentPhoto::create([
                'accomplishment_id' => $entry->id,
                'google_drive_link' => $update->mov_link,
                'file_name'         => 'Committee MOV',
            ]);
        }

        return $entry;
    }
}
