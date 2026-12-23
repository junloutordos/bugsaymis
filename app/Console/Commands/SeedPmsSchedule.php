<?php

namespace App\Console\Commands;

use App\Enums\ApprovalStep;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\ICTEquipment;
use App\Models\PMS;
use App\Models\Room;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\SnapshotService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Seeds one PMS schedule per room for every working CPU/System Unit and Monitor
 * (computer laboratories excluded): one weekday in each of two months.
 *
 * Dry-run by default; --apply writes and asks for the preparer's signing PIN
 * (hidden prompt — never an argument). Idempotent: a room that already has a
 * schedule for the current school year only gets its missing units attached.
 */
class SeedPmsSchedule extends Command
{
    protected $signature = 'pms:seed-schedule
        {--apply : Write to the database (default is a dry-run)}
        {--month1=2026-12 : First schedule month (YYYY-MM)}
        {--month2=2027-06 : Second schedule month (YYYY-MM)}
        {--first-day=1 : Earliest day of month1 to use}
        {--last-day=18 : Latest day of month1 to use}
        {--user= : Preparer name as stored on the user (default Tordos, Junlou R.)}
        {--cap=12 : Soft cap on units per day when spreading rooms}';

    protected $description = 'Seed PMS schedules for all CPUs and monitors of all offices (weekdays only, labs excluded)';

    private const CATEGORIES = ['CPU/System Unit', 'Monitor'];

    public function handle(SnapshotService $snapshots, DigitalSignatureService $sigs): int
    {
        $apply = (bool) $this->option('apply');

        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy) {
            $this->error('No current school year is set.');
            return self::FAILURE;
        }

        $preparer = User::where('name', $this->option('user') ?: 'Tordos, Junlou R.')->where('status', '<>', 'inactive')->first();
        if (! $preparer) {
            $this->error('Preparer not found.');
            return self::FAILURE;
        }

        // ── Units per room (working CPUs + monitors, labs excluded) ─────────────
        $units = ICTEquipment::whereIn('category', self::CATEGORIES)
            ->where('status', 'Good Working')
            ->whereNull('decommissioned_at')
            ->whereNotNull('room_id')
            ->get(['id', 'room_id'])
            ->groupBy('room_id');

        $rooms = Room::whereIn('id', $units->keys())
            ->get()
            ->reject(fn (Room $r) => $this->isLab($r))
            ->values();

        $plan = [];
        foreach ($rooms as $room) {
            $ids = $units[$room->id]->pluck('id')->all();
            $existing = $this->existingSchedule($room, $sy);
            $plan[] = [
                'room'     => $room,
                'ids'      => $ids,
                'existing' => $existing,
                'missing'  => $existing ? array_values(array_diff($ids, $existing->allEquipments()->pluck('ict_equipments.id')->all())) : $ids,
            ];
        }

        // ── Spread the NEW schedules over weekdays ─────────────────────────────
        $pool1 = $this->weekdays($this->option('month1'), (int) $this->option('first-day'), (int) $this->option('last-day'));
        $pool2 = $this->weekdays($this->option('month2'), 1, 31);
        if (! $pool1 || count($pool2) < count($pool1)) {
            $this->error('Not enough weekdays in the chosen windows.');
            return self::FAILURE;
        }
        $pool2 = array_slice($pool2, 0, count($pool1));

        $load = array_fill(0, count($pool1), 0);
        $slotOf = [];
        $new = collect($plan)->filter(fn ($p) => ! $p['existing'])->sortByDesc(fn ($p) => count($p['ids']));
        foreach ($new as $i => $p) {
            $slot = array_keys($load, min($load))[0];
            $load[$slot] += count($p['ids']);
            $slotOf[$i] = $slot;
        }
        $over = array_filter($load, fn ($n) => $n > (int) $this->option('cap'));

        // ── Report ──────────────────────────────────────────────────────────────
        $this->info(($apply ? 'APPLY' : 'DRY-RUN') . " — SY {$sy->name}, preparer: {$preparer->name}");
        $rows = [];
        foreach ($plan as $i => $p) {
            $rows[] = [
                $p['room']->code ?: $p['room']->name,
                count($p['ids']),
                $p['existing'] ? "TOP-UP #{$p['existing']->id} (+" . count($p['missing']) . ')' : 'NEW',
                isset($slotOf[$i]) ? $pool1[$slotOf[$i]]->toDateString() : '—',
                isset($slotOf[$i]) ? $pool2[$slotOf[$i]]->toDateString() : '—',
            ];
        }
        $this->table(['Room', 'Units', 'Action', 'Date 1', 'Date 2'], $rows);

        $this->line('Rooms: ' . count($plan) . ' | new schedules: ' . $new->count()
            . ' | top-ups: ' . (count($plan) - $new->count())
            . ' | units: ' . collect($plan)->sum(fn ($p) => count($p['ids'])));
        $this->line('Per-day load (units): ' . implode(', ', array_map(
            fn ($d, $n) => $pool1[$d]->format('M j') . "={$n}", array_keys($load), $load)));
        if ($over) {
            $this->warn('Some days exceed the soft cap (a single large room) — expected for big rooms.');
        }

        if (! $apply) {
            $this->comment('Dry-run only. Re-run with --apply to write.');
            return self::SUCCESS;
        }

        // ── Signing PIN (hidden prompt; never an argument) ──────────────────────
        if (! empty($preparer->signature_pin)) {
            $pin = (string) $this->secret("Signing PIN for {$preparer->name}");
            if (! $pin || ! $sigs->verifyPin($preparer, $pin)) {
                $this->error('PIN missing or incorrect — nothing was written.');
                return self::FAILURE;
            }
        }

        DB::transaction(function () use ($plan, $slotOf, $pool1, $pool2, $sy, $preparer, $snapshots, $sigs) {
            foreach ($plan as $i => $p) {
                if ($p['existing']) {
                    if ($p['missing']) {
                        $p['existing']->allEquipments()->syncWithoutDetaching($p['missing']);
                    }
                    continue;
                }

                $room = $p['room'];
                $area = $room->code ?: $room->name;

                $pms = PMS::create([
                    'title'           => "{$area} PMS",
                    'frequency'       => 'Bi-Annual',
                    'room_id'         => $room->id,
                    'office_area'     => $area,
                    'school_year_id'  => $sy->id,
                    'school_year'     => $sy->name,
                    'status'          => 'Pending',
                    'performed_by'    => $preparer->id,
                    'created_by'      => $preparer->id,
                    'approval_status' => 'pending',
                ]);

                foreach ([$pool1[$slotOf[$i]], $pool2[$slotOf[$i]]] as $d) {
                    $pms->dates()->create(['schedule_date' => $d->toDateString()]);
                }
                $pms->equipments()->syncWithoutDetaching($p['ids']);

                // Same as PMSController::store(): Prepared-By signature + snapshot.
                $sigs->sign(
                    signer:        $preparer,
                    signableType:  PMS::class,
                    signableId:    $pms->id,
                    documentTitle: "PMS Schedule: {$pms->title}",
                    contentToHash: PMS::class . $pms->id . 'prepared_by',
                    metadata:      ['stage' => 'prepared_by'],
                );
                $snapshots->recordApproval(
                    approvable: $pms,
                    step:       ApprovalStep::PMS_PREPARED,
                    sequence:   1,
                    action:     'prepared',
                    approver:   $preparer,
                );
            }
        });

        $this->info('Done.');
        return self::SUCCESS;
    }

    private function isLab(Room $room): bool
    {
        return (bool) preg_match('/^comlab/i', (string) $room->code)
            || stripos((string) $room->name, 'Computer Laboratory') === 0;
    }

    /** A schedule for this room in the current school year (by room_id, or the legacy office_area text). */
    private function existingSchedule(Room $room, SchoolYear $sy): ?PMS
    {
        return PMS::where(fn ($q) => $q->where('school_year_id', $sy->id)->orWhere('school_year', $sy->name))
            ->where(function ($q) use ($room) {
                $q->where('room_id', $room->id)
                  ->orWhere(fn ($q2) => $q2->whereNull('room_id')
                      ->whereIn('office_area', array_filter([$room->code, $room->name])));
            })
            ->orderBy('id')
            ->first();
    }

    /** Weekdays of a month within [from, to], excluding active holidays (recurring ones match month-day). @return Carbon[] */
    private function weekdays(string $month, int $from, int $to): array
    {
        $start = Carbon::createFromFormat('Y-m-d', "{$month}-01")->startOfDay();
        $end   = $start->copy()->endOfMonth()->startOfDay();

        $holidays = DB::table('holidays')->where('is_active', true)->get(['holiday_date', 'is_recurring']);
        $isHoliday = function (Carbon $d) use ($holidays) {
            foreach ($holidays as $h) {
                $hd = Carbon::parse($h->holiday_date);
                if ($h->is_recurring ? $hd->format('m-d') === $d->format('m-d') : $hd->isSameDay($d)) {
                    return true;
                }
            }
            return false;
        };

        $out = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            if ($d->day < $from || $d->day > $to || $d->isWeekend() || $isHoliday($d)) {
                continue;
            }
            $out[] = $d->copy();
        }
        return $out;
    }
}
