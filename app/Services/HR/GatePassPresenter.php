<?php

namespace App\Services\HR;

use App\Models\DigitalSignature;
use App\Models\GatePass;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One place that turns a raw `gatepass` row into what an approver needs to see: the gate pass
 * date and time, who filed it and when, the requester's division, and where it sits in the
 * approval chain. Used by the Approvals Inbox and the OCD Approval page so both show the same facts.
 *
 * The gatepass table stores the date and times as free varchar ("2026-11-13", "08:00"), so every
 * value is parsed defensively and falls back to the raw string rather than throwing.
 */
class GatePassPresenter
{
    /**
     * `gatepass` joined to the requester, their division and that division's chief.
     * The badge join is CAST on both sides because the two columns are typed differently.
     */
    public static function baseQuery(): Builder
    {
        return DB::table('gatepass')
            ->leftJoin('users', DB::raw('CAST(users.badge_id AS CHAR)'), '=', DB::raw('CAST(gatepass.badgeNumber AS CHAR)'))
            ->leftJoin('divisions', 'divisions.id', '=', 'users.division_id')
            ->leftJoin('users as division_chief', 'division_chief.id', '=', 'divisions.division_chief_id')
            ->leftJoin('users as unit_head_user', 'unit_head_user.id', '=', 'gatepass.unit_head_id')
            ->leftJoin('users as hr_checker', 'hr_checker.id', '=', 'gatepass.hr_checked_by')
            ->select(
                'gatepass.*',
                'unit_head_user.name as unit_head_name',
                'hr_checker.name as hr_checked_by_name',
                'users.name as requester_name',
                'users.position as requester_position',
                'users.division_id',
                'divisions.division_name as division_name',
                'division_chief.name as division_chief_name',
            );
    }

    /**
     * The same facts for an email or standalone page, from a gate pass id or any row/model carrying one.
     * Returns an all-null skeleton if the row has vanished, so a template never has to guard it.
     */
    public static function forMail(object|int|string $gatePass): array
    {
        $id = is_object($gatePass) ? ($gatePass->id ?? null) : $gatePass;
        $row = $id ? self::baseQuery()->where('gatepass.id', $id)->first() : null;
        if (! $row && is_object($gatePass)) {
            $row = $gatePass;
        }

        return self::present($row ?? (object) ['id' => $id]);
    }

    /** Signatures for the given gate passes, grouped by gate pass id. */
    public static function signaturesFor(iterable $ids): Collection
    {
        $ids = collect($ids)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return DigitalSignature::with('signer:id,name')
            ->where('signable_type', GatePass::class)
            ->whereIn('signable_id', $ids)
            ->orderBy('signed_at')
            ->get()
            ->groupBy('signable_id');
    }

    /**
     * @param  Collection|null  $signatures  this gate pass's DigitalSignature rows (see signaturesFor)
     */
    public static function present(object $r, ?Collection $signatures = null): array
    {
        $signatures ??= collect();
        $date = self::parseDate($r->gatepass_date ?? null);
        $timeOut = self::formatTime($r->gatepass_timeout ?? null);
        $timeIn = self::formatTime($r->gatepass_timein ?? null);
        $timeRange = ($timeOut || $timeIn) ? (($timeOut ?: '—').' – '.($timeIn ?: '—')) : null;

        $dateLabel = $date ? $date->format('D, M j, Y') : (self::clean($r->gatepass_date ?? null) ?: null);
        $when = self::when($date);

        $filedAt = self::parseMoment($r->created_at ?? null);
        $dcSig = self::stageSignature($signatures, 'dc_approval');
        $dcAt = $dcSig?->signed_at ?? self::parseMoment($r->date_time_approved ?? null);
        $hrCheckedAt = self::parseMoment($r->hr_checked_at ?? null);

        return [
            'id' => $r->id,
            'controlno' => $r->controlno ?? null,
            'status' => $r->status ?? null,
            // "Office Time" was the old spelling; rows filed by not-yet-migrated code may still carry it.
            'type' => (self::clean($r->gatepass_type ?? null) === 'Office Time' ? 'Official Time' : self::clean($r->gatepass_type ?? null)) ?: null,
            'destination' => self::clean($r->destination ?? null) ?: null,
            'purpose' => self::clean($r->purpose ?? null) ?: null,
            'remarks' => self::clean($r->remarks ?? null) ?: null,
            'requester_name' => $r->requester_name ?? null,
            'requester_position' => $r->requester_position ?? null,
            'division_name' => $r->division_name ?? null,
            'division_chief_name' => $r->division_chief_name ?? null,
            'date' => $date?->toDateString(),
            'date_label' => $dateLabel,
            'date_tile' => $date ? ['month' => strtoupper($date->format('M')), 'day' => $date->format('j'), 'weekday' => $date->format('D')] : null,
            'when' => $when,
            'time_out_label' => $timeOut,
            'time_in_label' => $timeIn,
            'time_range' => $timeRange,
            'event_label' => collect([$dateLabel, $timeRange])->filter()->implode(' · ') ?: null,
            'filed_at' => $filedAt?->toISOString(),
            'filed_label' => $filedAt?->format('M d, Y h:i A'),
            'dc_approved_at' => $dcAt?->toISOString(),
            'dc_approved_label' => $dcAt?->format('M d, Y h:i A'),
            'hr_checked_at' => $hrCheckedAt?->toISOString(),
            'hr_checked_label' => $hrCheckedAt?->format('M d, Y h:i A'),
            'hr_checked_by' => $r->hr_checked_by_name ?? null,
            'timeline' => self::timeline($r, $signatures, $filedAt, $dcSig, $dcAt),
        ];
    }

    /**
     * Filed → Unit Head (only when the employee has one) → Division Chief → Campus Director (only for a Division
     * Chief's own request and for passes filed before QMS 4.10), in the shape the shared ApprovalTimeline renders.
     */
    public static function timeline(object $r, Collection $signatures, ?Carbon $filedAt, ?DigitalSignature $dcSig, ?Carbon $dcAt): array
    {
        $status = $r->status ?? '';
        $hasUnitHead = ! empty($r->unit_head_id ?? null) || in_array($status, ['Unit Head Pending', 'Unit Head Declined'], true);
        $campusDirectorStep = in_array($status, ['Division Approved', 'OCD Approved', 'OCD Declined'], true);
        $pastDivision = in_array($status, ['Division Approved', 'Approved', 'OCD Approved', 'OCD Declined'], true);
        $submission = self::stageSignature($signatures, 'submission');
        $uhSig = self::stageSignature($signatures, 'uh_approval');
        $ocdSig = self::stageSignature($signatures, 'ocd_approval');

        $uhState = match (true) {
            $status === 'Unit Head Pending' => 'current',
            $status === 'Unit Head Declined' => 'done',
            default => 'done',
        };

        $dcState = match (true) {
            $pastDivision && $dcAt !== null => 'done',
            $pastDivision => 'skipped',
            $status === 'Pending' => 'current',
            default => 'pending',
        };

        $ocdState = match ($status) {
            'OCD Approved' => 'done',
            'Division Approved' => 'current',
            default => 'pending',
        };

        $steps = [[
            'key' => 'filed', 'label' => 'Filed by', 'position' => ($r->requester_position ?? null) ?: 'Requester',
            'name' => $r->requester_name ?? null, 'at' => $filedAt?->toISOString(), 'state' => 'done',
            'note' => null, 'verify_token' => $submission?->verification_token,
        ]];

        if ($hasUnitHead) {
            $steps[] = [
                'key' => 'unit_head', 'label' => 'Unit Head', 'position' => 'Unit Head',
                'name' => $uhSig?->signer?->name ?? ($r->unit_head_name ?? null),
                'at' => ($uhSig?->signed_at ?? self::parseMoment($r->unit_head_acted_at ?? null))?->toISOString(),
                'state' => $uhState,
                'note' => $status === 'Unit Head Declined' ? 'Declined' : null,
                'verify_token' => $uhSig?->verification_token,
            ];
        }

        $steps[] = [
            'key' => 'division_chief', 'label' => 'Division Chief', 'position' => 'Division Chief',
            'name' => $dcState === 'skipped' ? null : ($dcSig?->signer?->name ?? $r->division_chief_name ?? null),
            'at' => $dcAt?->toISOString(), 'state' => $dcState,
            'note' => $dcState === 'skipped' ? 'Filed by a Division Chief or OCD staff, so no Division Chief step' : ($status === 'Division Declined' ? 'Declined' : null),
            'verify_token' => $dcSig?->verification_token,
        ];

        if ($campusDirectorStep) {
            $steps[] = [
                'key' => 'ocd', 'label' => 'Campus Director', 'position' => 'Office of the Campus Director',
                'name' => $ocdSig?->signer?->name ?? 'Office of the Campus Director',
                'at' => $ocdSig?->signed_at?->toISOString(), 'state' => $ocdState,
                'note' => $status === 'OCD Declined' ? 'Declined' : null,
                'verify_token' => $ocdSig?->verification_token,
            ];
        }

        return $steps;
    }

    public static function parseDate(mixed $value): ?Carbon
    {
        $value = self::clean($value);
        if ($value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function formatTime(mixed $value): ?string
    {
        $value = self::clean($value);
        if ($value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->format('g:i A');
        } catch (\Throwable) {
            return $value;
        }
    }

    /** A stored timestamp (ISO-8601 from the browser, or a DB datetime), in the app timezone. */
    public static function parseMoment(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->setTimezone(config('app.timezone'));
        }
        $value = self::clean($value);
        if ($value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Where the gate pass date sits relative to today: a pending pass for a past date is flagged. */
    private static function when(?Carbon $date): ?array
    {
        if (! $date) {
            return null;
        }
        $days = (int) round(Carbon::today(config('app.timezone'))->diffInDays($date->copy()->setTimezone(config('app.timezone'))->startOfDay(), false));

        return match (true) {
            $days === 0 => ['key' => 'today', 'label' => 'Today', 'days' => 0],
            $days === 1 => ['key' => 'tomorrow', 'label' => 'Tomorrow', 'days' => 1],
            $days > 1 => ['key' => 'upcoming', 'label' => "In {$days} days", 'days' => $days],
            $days === -1 => ['key' => 'past', 'label' => 'Yesterday', 'days' => $days],
            default => ['key' => 'past', 'label' => abs($days).' days ago', 'days' => $days],
        };
    }

    private static function stageSignature(Collection $signatures, string $stage): ?DigitalSignature
    {
        return $signatures->last(fn ($s) => ($s->metadata['stage'] ?? null) === $stage);
    }

    private static function clean(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }
}
