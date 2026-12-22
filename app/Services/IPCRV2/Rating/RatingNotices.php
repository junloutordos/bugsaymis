<?php

namespace App\Services\IPCRV2\Rating;

use App\Mail\IpcrV2RowsToRateMail;
use App\Models\Division;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;

/** Who is told what while rows are being rated. */
class RatingNotices
{
    /**
     * One notice per rater, however many rows they have.
     *
     * @return list<int> the raters told
     */
    public function rowsToRate(IpcrV2Record $record): array
    {
        $record->loadMissing('user', 'period');
        $counts = app(RowRatingService::class)->openRows($record)
            ->whereNotNull('rater_id')
            ->where('rater_id', '<>', $record->user_id)
            ->countBy('rater_id');

        foreach (User::whereIn('id', $counts->keys())->get() as $rater) {
            $n = $counts[$rater->id];
            $this->send($record, $rater, "{$n} " . ($n === 1 ? 'row' : 'rows') . " to rate for {$record->user?->name}", route('ipcr-v2.rating.index'));
        }

        return $counts->keys()->map(fn ($id) => (int) $id)->all();
    }

    public function rowReassigned(IpcrV2Record $record, User $rater): void
    {
        $record->loadMissing('user', 'period');
        $this->send($record, $rater, "A row on {$record->user?->name}'s IPCR was reassigned to you to rate", route('ipcr-v2.rating.index'));
    }

    public function reminder(IpcrV2Record $record, User $rater, int $rows): void
    {
        $record->loadMissing('user', 'period');
        $this->send($record, $rater, "Reminder: {$rows} " . ($rows === 1 ? 'row' : 'rows') . " still to rate for {$record->user?->name}", route('ipcr-v2.rating.index'));
    }

    public function needsConfirmation(IpcrV2Record $record): void
    {
        $record->loadMissing('user', 'period');
        $this->tellChief($record, "A row on {$record->user?->name}'s IPCR is marked not applicable and needs your confirmation");
    }

    public function allResolved(IpcrV2Record $record): void
    {
        $record->loadMissing('user', 'period');
        $this->tellChief($record, "Every row on {$record->user?->name}'s IPCR is rated: it can be submitted to PMT");
    }

    /** The Division Chief, or the Campus Director when the employee is the chief or has none. */
    private function tellChief(IpcrV2Record $record, string $headline): void
    {
        $chiefId = (int) Division::where('id', $record->user?->division_id)->value('division_chief_id');
        $recipients = $chiefId && $chiefId !== $record->user_id
            ? User::whereKey($chiefId)->get()
            : User::havingRole('OCD')->where('id', '<>', $record->user_id)->get();

        foreach ($recipients as $recipient) {
            $this->send($record, $recipient, $headline, route('division-chief-ipcr-v2.show', $record->id));
        }
    }

    private function send(IpcrV2Record $record, User $recipient, string $headline, string $url): void
    {
        NotificationService::notifyUser($recipient, 'IPCR V2', $record->period?->label ?? "IPCR V2 #{$record->id}", $headline, $url);
        Mail::to($recipient->email)->queue(new IpcrV2RowsToRateMail($record, $recipient, $headline, $url));
    }
}
