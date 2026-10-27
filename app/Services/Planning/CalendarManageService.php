<?php

namespace App\Services\Planning;

use App\Events\Planning\CalendarUpdated;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Planning Office writes to the programmed calendar: create, edit, cancel — each with an audit row. */
class CalendarManageService
{
    public function __construct(private CalendarService $calendar) {}

    /** @param array{title:string,kind:string,dates:array,budget:float|int|string,proponent_id?:?int,office_id?:?int,allows_concurrent?:bool,remarks?:?string,school_year_id?:?int} $data */
    public function create(array $data, User $actor, string $action = 'created', bool $announce = true): CalendarActivity
    {
        return DB::transaction(function () use ($data, $actor, $action, $announce) {
            $a = CalendarActivity::create([
                'school_year_id'    => $data['school_year_id'] ?? SchoolYear::where('is_current', true)->value('id'),
                'kind'              => $data['kind'],
                'title'             => trim($data['title']),
                'status'            => 'programmed',
                'budget'            => $data['budget'],
                'budget_remaining'  => $data['budget'],
                'proponent_id'      => $data['proponent_id'] ?? null,
                'office_id'         => $data['office_id'] ?? null,
                'allows_concurrent' => $data['allows_concurrent'] ?? false,
                'source'            => 'planning',
                'remarks'           => $data['remarks'] ?? null,
                'created_by'        => $actor->id,
            ]);
            $this->syncDates($a, $data['dates']);
            $this->log($a, $action, null, $this->snapshot($a), $actor);
            $announce && CalendarUpdated::announce();

            return $a;
        });
    }

    public function update(CalendarActivity $a, array $data, User $actor): CalendarActivity
    {
        $this->assertEditable($a);

        return DB::transaction(function () use ($a, $data, $actor) {
            $before = $this->snapshot($a);
            $delta = (float) $data['budget'] - (float) $a->budget;

            $a->update([
                'school_year_id'    => $data['school_year_id'] ?? $a->school_year_id,
                'kind'              => $data['kind'],
                'title'             => trim($data['title']),
                'budget'            => $data['budget'],
                'budget_remaining'  => max(0, (float) $a->budget_remaining + $delta),
                'proponent_id'      => $data['proponent_id'] ?? null,
                'office_id'         => $data['office_id'] ?? null,
                'allows_concurrent' => $data['allows_concurrent'] ?? false,
                'remarks'           => $data['remarks'] ?? null,
            ]);
            $this->syncDates($a, $data['dates']);
            $this->log($a, 'updated', $before, $this->snapshot($a), $actor);
            CalendarUpdated::announce();

            return $a;
        });
    }

    public function cancel(CalendarActivity $a, string $reason, User $actor): CalendarActivity
    {
        $this->assertEditable($a);

        return DB::transaction(function () use ($a, $reason, $actor) {
            $before = $this->snapshot($a);
            $a->update(['status' => 'cancelled', 'budget_remaining' => 0]);
            $this->log($a, 'cancelled', $before, $this->snapshot($a), $actor, $reason);
            CalendarUpdated::announce();

            return $a;
        });
    }

    private function assertEditable(CalendarActivity $a): void
    {
        if ($a->status === 'cancelled') {
            throw ValidationException::withMessages(['activity' => 'This activity is cancelled and can no longer be edited.']);
        }
    }

    private function syncDates(CalendarActivity $a, array $dates): void
    {
        $a->dates()->delete();
        foreach ($this->calendar->normalizeDates($dates) as $d) {
            $a->dates()->create(['date' => $d]);
        }
        $a->unsetRelation('dates');
    }

    private function snapshot(CalendarActivity $a): array
    {
        return [
            'title'             => $a->title,
            'kind'              => $a->kind,
            'status'            => $a->status,
            'budget'            => (float) $a->budget,
            'budget_remaining'  => (float) $a->budget_remaining,
            'proponent_id'      => $a->proponent_id,
            'office_id'         => $a->office_id,
            'allows_concurrent' => (bool) $a->allows_concurrent,
            'dates'             => $a->dates()->pluck('date')->map(fn ($d) => $d->format('Y-m-d'))->all(),
        ];
    }

    private function log(CalendarActivity $a, string $action, ?array $before, ?array $after, User $actor, ?string $reason = null): void
    {
        CalendarActivityLog::create([
            'calendar_activity_id' => $a->id,
            'actor_id'             => $actor->id,
            'action'               => $action,
            'before'               => $before,
            'after'                => $after,
            'reason'               => $reason,
        ]);
    }
}
