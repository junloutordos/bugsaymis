<?php

namespace App\Services\Planning;

use App\Mail\CalendarNoticeMail;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarDateChangeRequest;
use App\Models\Planning\CalendarProposal;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/** In-app bell + email for the Calendar of Activities. A failed notice never breaks the calendar action. */
class CalendarNotifier
{
    private const TYPE = 'Calendar of Activities';

    /** Someone needs the dates this holder's activity occupies. */
    public function requested(CalendarDateChangeRequest $r): void
    {
        $r->loadMissing(['affectedActivity.coProponents', 'proposal.proponent', 'holder']);
        $who = $r->proposal->proponent?->name ?? 'A colleague';
        $rows = [
            'Requested by' => $who,
            'For'          => $r->proposal->title,
            'Dates wanted' => $this->dates($r->requested_dates),
            'Your activity' => $r->affectedActivity->title,
            'Please answer by' => $r->due_at?->format('F j, Y') ?? '—',
        ];

        if ($r->holder) {
            $this->send($r->holder, 'Date change requested', "{$who} needs dates that your activity currently holds.", $rows, 'Review the request', "Accept and pick new dates, or keep your dates. If you do not answer in time it goes to the Planning Office.", 'Please answer');
        }
        foreach ($r->affectedActivity->coProponents->reject(fn ($u) => $u->id === $r->holder_id) as $co) {
            $this->send($co, 'Date change requested', "{$who} needs dates that an activity you share currently holds.", $rows, 'Review the request', 'Any one of the activity\'s proponents can answer.', 'Please answer');
        }
        if (! $r->holder) {
            $this->sendToPlanning('Date change needs the Planning Office', "{$who} needs dates held by an activity with no assigned proponent.", $rows);
        }
    }

    /** The holder answered; tell the proponent. */
    public function answered(CalendarDateChangeRequest $r, bool $accepted): void
    {
        $r->loadMissing(['affectedActivity', 'proposal.proponent']);
        $proponent = $r->proposal->proponent;
        if (! $proponent) {
            return;
        }
        $rows = ['Activity' => $r->affectedActivity->title, 'Your proposal' => $r->proposal->title];
        $accepted
            ? $this->send($proponent, 'Date holder accepted the change', "The holder of {$r->affectedActivity->title} agreed to move.", $rows + ['Moved to' => $this->dates($r->new_dates ?? [])])
            : $this->send($proponent, 'Date holder kept their date — choose another', "The holder of {$r->affectedActivity->title} kept their dates, so please choose other dates for your proposal.", $rows, 'Choose other dates');
    }

    /** Nobody answered in time. */
    public function escalated(CalendarDateChangeRequest $r): void
    {
        $r->loadMissing(['affectedActivity', 'proposal.proponent', 'holder']);
        $rows = [
            'Requested by' => $r->proposal->proponent?->name ?? '—',
            'Holder' => $r->holder?->name ?? 'No proponent assigned',
            'Activity' => $r->affectedActivity->title,
            'Dates wanted' => $this->dates($r->requested_dates),
        ];
        $this->sendToPlanning('Date change request escalated', 'A date change request was not answered in time and needs the Planning Office.', $rows);
        if ($r->holder) {
            $this->send($r->holder, 'Date change request escalated', "Your date change request for {$r->affectedActivity->title} was passed to the Planning Office.", $rows);
        }
    }

    /** One of this person's entries was cancelled to make room for a logged proposal. */
    public function cancelledForProposal(CalendarActivity $a, CalendarProposal $p): void
    {
        if ($a->proponent) {
            $this->send($a->proponent, 'Your activity was cancelled', "{$a->title} was cancelled on the calendar to make room for another proposal.", ['Cancelled' => $a->title, 'Replaced by' => $p->title]);
        }
    }

    /** One of this person's entries was moved to other dates by a logged proposal. */
    public function rescheduled(CalendarActivity $a, CalendarProposal $p): void
    {
        $a->loadMissing('dates');
        if ($a->proponent) {
            $this->send($a->proponent, 'Your activity moved to new dates', "{$a->title} now has new dates on the calendar.", ['Activity' => $a->title, 'New dates' => $this->dates($a->dates->pluck('date')->map->format('Y-m-d')->all())]);
        }
    }

    /** Planning Officers; Administrators only when nobody holds the role. */
    public function planningOfficers(): Collection
    {
        $officers = User::where('status', '<>', 'inactive')
            ->whereHas('roles.permissions', fn ($q) => $q->where('name', 'planning.calendar.override'))->get();

        return $officers->isNotEmpty() ? $officers : User::havingRole('Administrator')->where('status', '<>', 'inactive')->get();
    }

    private function sendToPlanning(string $status, string $intro, array $rows): void
    {
        $this->planningOfficers()->each(fn (User $u) => $this->send($u, $status, $intro, $rows, 'Review the request'));
    }

    private function send(User $user, string $status, string $intro, array $rows, string $btn = 'Open the calendar', ?string $callout = null, ?string $calloutTitle = null): void
    {
        $url = route('planning.calendar.index');
        try {
            NotificationService::notifyUser($user, self::TYPE, $rows['Activity'] ?? $rows['For'] ?? $rows['Cancelled'] ?? 'Calendar', $status, $url);
        } catch (\Throwable) {
        }
        try {
            if ($user->email) {
                Mail::to($user->email)->queue(new CalendarNoticeMail($user->name, $status, $intro, $rows, $url, $btn, $callout, $calloutTitle));
            }
        } catch (\Throwable $e) {
            logger()->warning('Calendar mail failed: '.$e->getMessage());
        }
    }

    private function dates(array $dates): string
    {
        return collect($dates)->sort()->map(fn ($d) => \Carbon\Carbon::parse($d)->format('M j, Y'))->implode(', ');
    }
}
