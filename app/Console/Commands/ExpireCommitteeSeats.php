<?php

namespace App\Console\Commands;

use App\Models\Committee;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\User;
use App\Services\Committee\CommitteeMembershipLogger;
use App\Services\FacultyLoading\CommitteeRosterService;
use App\Services\NotificationService;
use App\Services\PerformanceManagement\CommitteeIpcrSyncService;
use Illuminate\Console\Command;

/**
 * Ends committee seats whose time is up, then lets the roster service do the usual clean-up (seat inactive, load row
 * removed, Employee Function + IPCR items re-synced; items that already carry accomplishments are kept).
 *
 *  - a member whose term_ends_at has passed (or whose term_starts_at is still ahead) is not seated;
 *  - a seasonal committee outside its season, or a school-year committee of another school year, holds no seats.
 *
 * The chair and the member are notified once, when their seat actually ends. Dates are kept, so a member whose term
 * starts later is seated automatically on that day by the next run.
 */
class ExpireCommitteeSeats extends Command
{
    protected $signature = 'committees:expire-seats {--dry-run : List what would end without changing anything}';
    protected $description = 'Deactivate committee seats past their term/season end and sync the members\' IPCR items';

    public function handle(CommitteeRosterService $roster, CommitteeMembershipLogger $log): int
    {
        $term = AcademicTerm::where('is_current', true)->first();
        if (! $term) {
            $this->warn('No current academic term — nothing to do.');

            return self::SUCCESS;
        }

        $dry   = (bool) $this->option('dry-run');
        $ended = 0;

        Committee::query()->whereNull('revoked_at')->with(['members', 'head:id,name'])->get()->each(function (Committee $committee) use ($roster, $log, $term, $dry, &$ended) {
            $active = FacultyCommitteeAssignment::where('committee_id', $committee->id)
                ->where('academic_term_id', $term->id)->where('status', 'active')->get(['id', 'user_id']);
            if ($active->isEmpty() && $committee->holdsSeatsIn($term) === false) {
                return;
            }

            $today    = now()->toDateString();
            $holds    = $committee->holdsSeatsIn($term);
            $inWindow = $committee->members->filter(fn ($m) => ($m->pivot->term_starts_at === null || substr((string) $m->pivot->term_starts_at, 0, 10) <= $today)
                && ($m->pivot->term_ends_at === null || substr((string) $m->pivot->term_ends_at, 0, 10) >= $today))->pluck('id');

            // Seats that the roster rules no longer allow.
            $shouldHold = $holds ? $inWindow->push($committee->head_id)->filter()->unique() : collect();
            $leaving    = $active->pluck('user_id')->unique()->diff($shouldHold);

            $starting = $holds ? $inWindow->diff($active->pluck('user_id')) : collect();

            if ($leaving->isEmpty() && $starting->isEmpty()) {
                return;
            }

            $this->line(sprintf('[%s] %d ending, %d starting', $committee->name, $leaving->count(), $starting->count()));
            if ($dry) {
                $ended += $leaving->count();

                return;
            }

            $roster->reconcileCurrentTerm($committee);

            $why = ! $holds ? 'the committee is no longer active this term' : 'their term on the committee ended';
            foreach (User::whereIn('id', $leaving)->get() as $member) {
                $log->record($committee->id, $member->id, 'left', null, null, 'Seat ended automatically');
                $this->notify($member, $committee, "Your seat ended — {$why}");
                if ($committee->head && $committee->head->id !== $member->id) {
                    $this->notify($committee->head, $committee, "{$member->name}'s seat ended — {$why}");
                }
                $ended++;
            }
        });

        $this->info(($dry ? 'Would end ' : 'Ended ') . $ended . ' seat(s).');

        return self::SUCCESS;
    }

    private function notify(User $user, Committee $committee, string $status): void
    {
        try {
            NotificationService::notifyUser($user, 'Committee Seat', $committee->name, $status, route('pm-committees.show', $committee->id));
        } catch (\Throwable $e) {
            logger()->warning('Committee seat-expiry notice failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
