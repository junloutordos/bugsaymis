<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\SchoolCalendarService;
use App\Services\StudentAttendance\StudentPushService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AdmissionSlipRequestService
{
    public const REGISTRAR_PERMISSION = 'homeroom-attendance.admission-slip.issue';

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipSigningService $signing,
        private AdmissionSlipDocumentStore $documents,
        private RosterService $roster,
        private StudentPushService $push,
        private SchoolCalendarService $calendar,
    ) {
    }

    /** @param array<int,string> $itemKeys keys from AdmissionSlipService::pendingForStudent */
    public function submit(int $studentId, array $itemKeys, string $reason, ?string $attachmentType, ?string $documentBase64): AdmissionSlipRequest
    {
        $itemKeys = array_values(array_unique($itemKeys));
        abort_if($itemKeys === [], 422, 'Select at least one attendance item.');

        $enrollment = $this->slips->currentEnrollment($studentId);
        abort_if(! $enrollment, 422, 'You are not enrolled in the current school year.');

        $available = $this->slips->pendingForStudent($studentId)->keyBy('item_key');
        $items = [];
        foreach ($itemKeys as $key) {
            $item = $available->get($key);
            abort_if(! $item, 422, 'One or more selected items no longer need a slip.');
            abort_if($item['request_status'] === 'pending', 422, 'One or more selected items already have a pending request.');
            $items[] = [
                'type' => $item['type'],
                'reference_id' => $item['reference_id'],
                'date' => $item['date'],
                'infraction_type' => $item['infraction_type'],
            ];
        }

        // Validate + store the document only after every cheap check passed (no orphaned S3 objects on a 422).
        $path = $documentBase64 ? $this->documents->store($documentBase64, $studentId) : null;

        $request = AdmissionSlipRequest::create([
            'student_id' => $studentId,
            'section_id' => $enrollment->section_id,
            'school_year_id' => $enrollment->school_year_id,
            'items' => $items,
            'reason' => $reason,
            'attachment_type' => $attachmentType,
            'supporting_document_path' => $path,
            'status' => 'pending',
        ]);

        $this->notifyRegistrars($request);

        return $request;
    }

    public function cancel(AdmissionSlipRequest $request, int $studentId): void
    {
        abort_unless($request->student_id === $studentId, 404);

        DB::transaction(function () use ($request) {
            $locked = AdmissionSlipRequest::whereKey($request->id)->lockForUpdate()->first();
            abort_unless($locked && $locked->status === 'pending', 422, 'Only pending requests can be cancelled.');
            $locked->update(['status' => 'cancelled']);
        });
    }

    public function approve(
        AdmissionSlipRequest $request,
        int $reviewerId,
        string $excusedStatus,
        ?int $offenseCount = null,
        ?string $attachmentType = null,
        ?string $note = null,
        ?string $unexcusedReason = null,
        ?string $unexcusedReasonOther = null,
        ?array $decisions = null,
        bool $signNow = false,
        ?string $pin = null,
    ): AdmissionSlipRequest {
        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        [$locked, $slips, $summary] = DB::transaction(function () use ($request, $reviewerId, $excusedStatus, $offenseCount, $attachmentType, $note, $term, $unexcusedReason, $unexcusedReasonOther, $decisions) {
            // Row lock: two Registrars (or a student cancelling) cannot act on the same request at once.
            $locked = AdmissionSlipRequest::whereKey($request->id)->lockForUpdate()->first();
            abort_unless($locked && $locked->status === 'pending', 422, 'This request has already been reviewed.');

            $groups = collect($locked->items)->groupBy(fn ($i) => $i['infraction_type'].'|'.$i['date']);
            // Each date is looked up in the student's CURRENT pending list by what it is, not by the record key stored
            // at filing time (that key changes when e.g. homeroom attendance is taken later). A date with no match is
            // already covered by another slip and is skipped — it must not block the dates that still need a decision.
            $current = $this->currentFor($locked);
            $open = $groups->filter(fn ($items, $key) => $current[$key] !== null);
            abort_if($offenseCount !== null && $open->count() > 1, 422, 'A count can only be set when the request covers a single incident.');
            $perGroup = $decisions === null
                ? $open->map(fn () => ['action' => 'approve', 'excused_status' => $excusedStatus, 'unexcused_reason' => $unexcusedReason, 'unexcused_reason_other' => $unexcusedReasonOther])
                : $this->resolveDecisions($open->keys()->all(), $groups->keys()->all(), $decisions);

            $slips = [];
            $outcomes = [];
            $summary = ['excused' => 0, 'unexcused' => 0, 'rejected' => 0, 'already' => 0];
            foreach ($groups as $key => $items) {
                if ($current[$key] === null) {
                    $outcomes[$key] = ['outcome' => 'already_issued'];
                    $summary['already']++;

                    continue;
                }
                $decision = $perGroup[$key];
                if ($decision['action'] === 'reject') {
                    $outcomes[$key] = ['outcome' => 'rejected', 'note' => $decision['note']];
                    $summary['rejected']++;

                    continue;
                }

                $now = $current[$key];
                $outcomes[$key] = ['outcome' => 'approved'];
                $summary[$decision['excused_status']]++;
                $slips[] = $this->slips->issue([
                    'student_id' => $locked->student_id,
                    'section_id' => $locked->section_id,
                    'infraction_date' => $now['date'],
                    'infraction_type' => $now['infraction_type'],
                    'excused_status' => $decision['excused_status'],
                    'unexcused_reason' => $decision['unexcused_reason'] ?? null,
                    'unexcused_reason_other' => $decision['unexcused_reason_other'] ?? null,
                    'reason' => $locked->reason,
                    'offense_count' => $offenseCount ?? $this->defaultOffenseCount($now['infraction_type'], $items->count()),
                    'attachment_type' => $attachmentType ?? $locked->attachment_type,
                    'supporting_document_path' => $locked->supporting_document_path,
                ], $reviewerId, $term->id, notify: false);
            }

            $update = [
                'status' => 'approved',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'decision_note' => $note ?: ($slips === [] ? 'Every date was already covered by a slip issued earlier.' : null),
                'admission_slip_ids' => collect($slips)->pluck('id')->all(),
            ];
            if ($decisions !== null || $summary['already'] > 0) {
                // Per-date outcome kept on the item itself (JSON), so dates declined or already covered stay visible to the student.
                $update['items'] = collect($locked->items)
                    ->map(fn ($i) => $i + $outcomes[$i['infraction_type'].'|'.$i['date']])
                    ->all();
            }
            $locked->update($update);

            return [$locked, $slips, $summary];
        });

        // Real-time broadcasts / pushes only after the transaction has committed.
        foreach ($slips as $slip) {
            $this->slips->notifyRecipients($slip);
        }

        // Registrar signs what this approval issued (the PIN was already checked by the controller).
        if ($signNow && $slips !== []) {
            $this->signing->signIssued(User::findOrFail($reviewerId), $slips, $pin);
        }

        $this->push->send(
            $locked->student_id,
            'Class Admission Slip approved',
            $this->decisionMessage($summary, $decisions === null && $summary['already'] === 0 ? $excusedStatus : null).($note ? " {$note}" : ''),
            ['type' => 'admission_slip_decision', 'request_id' => $locked->id],
        );

        return $locked->fresh();
    }

    /**
     * Validates the Registrar's per-date decisions. Every date that is still OPEN needs exactly one decision; dates
     * already covered by another slip need none (a decision sent for them is ignored). Unknown dates are refused.
     *
     * @param array<int,string> $openKeys   group keys ("infraction_type|date") still awaiting a slip
     * @param array<int,string> $allKeys    every group key of the request
     * @return array<string,array<string,mixed>> keyed by open group
     */
    private function resolveDecisions(array $openKeys, array $allKeys, array $decisions): array
    {
        $byKey = collect($decisions)->keyBy('key');
        abort_if($byKey->count() !== count($decisions) || $byKey->keys()->diff($allKeys)->isNotEmpty()
            || collect($openKeys)->diff($byKey->keys())->isNotEmpty(), 422, 'Each date in the request needs exactly one decision.');

        $resolved = [];
        foreach ($openKeys as $key) {
            $d = $byKey[$key];
            $action = $d['action'] ?? null;
            if ($action === 'reject') {
                abort_if(trim((string) ($d['note'] ?? '')) === '', 422, 'Remarks are required for each date that is returned.');
                $resolved[$key] = ['action' => 'reject', 'note' => trim($d['note'])];

                continue;
            }
            abort_if($action !== 'approve' || ! in_array($d['excused_status'] ?? null, ['excused', 'unexcused'], true), 422, 'Choose Excused, Unexcused or Returned for each date.');
            if ($d['excused_status'] === 'unexcused') {
                abort_if(! in_array($d['unexcused_reason'] ?? null, array_keys(\App\Models\HomeroomAttendance\AdmissionSlip::UNEXCUSED_REASON_LABELS), true), 422, 'Pick a reason for each Unexcused date.');
                abort_if($d['unexcused_reason'] === 'others' && trim((string) ($d['unexcused_reason_other'] ?? '')) === '', 422, 'Specify the reason for each Unexcused date.');
            }
            $resolved[$key] = [
                'action' => 'approve',
                'excused_status' => $d['excused_status'],
                'unexcused_reason' => $d['excused_status'] === 'unexcused' ? $d['unexcused_reason'] : null,
                'unexcused_reason_other' => $d['excused_status'] === 'unexcused' && $d['unexcused_reason'] === 'others' ? trim($d['unexcused_reason_other']) : null,
            ];
        }
        abort_if($resolved !== [] && collect($resolved)->where('action', 'approve')->isEmpty(), 422, 'Approve at least one date, or return the whole request instead.');

        return $resolved;
    }

    /**
     * For each date of the request (keyed "infraction_type|date"), the student's matching CURRENT pending item, or
     * null when nothing is pending for it any more (another slip already covers it).
     *
     * @return array<string,?array>
     */
    public function currentFor(AdmissionSlipRequest $request): array
    {
        $pending = $this->slips->pendingForStudent((int) $request->student_id)->values();
        $used = [];
        $out = [];
        foreach (collect($request->items)->groupBy(fn ($i) => $i['infraction_type'].'|'.$i['date']) as $key => $items) {
            $found = null;
            foreach ($items as $item) {
                if ($found = $this->matchPending($item, $pending, $used)) {
                    $used[$found['item_key']] = true;

                    break;
                }
            }
            $out[$key] = $found;
        }

        return $out;
    }

    /**
     * Same record first; otherwise the same day and level. A subject-level absence the adviser's later homeroom
     * attendance turned into a suspected cut class (or the reverse) is still the same incident.
     */
    private function matchPending(array $item, $pending, array $used): ?array
    {
        $free = $pending->reject(fn ($p) => isset($used[$p['item_key']]));
        if ($exact = $free->firstWhere('item_key', $item['type'].':'.$item['reference_id'])) {
            return $exact;
        }

        $sameDay = $free->filter(fn ($p) => (string) $p['date'] === (string) $item['date']);
        if ($item['type'] === 'flag') {
            // A flag item the adviser's whole-day homeroom attendance has since taken under its wing.
            $event = AdmissionSlip::FLAG_INFRACTIONS[$item['infraction_type']][0] ?? null;

            return $event ? $sameDay->first(fn ($p) => $p['type'] === 'homeroom' && AdmissionSlip::wholeDayCoversFlag($p['infraction_type'], $event)) : null;
        }
        if ($item['type'] === 'activity') {
            // An activity item the adviser's whole-day homeroom absence has since taken under its wing.
            return $sameDay->first(fn ($p) => $p['type'] === 'homeroom' && AdmissionSlip::wholeDayCoversActivity($p['infraction_type']));
        }
        if (! in_array($item['type'], ['subject_only', 'subject_cutting'], true)) {
            return $sameDay->first(fn ($p) => $p['type'] === 'homeroom' && $p['infraction_type'] === $item['infraction_type']);
        }

        $preferences = in_array($item['infraction_type'], ['subject_absence', 'subject_tardy'], true)
            ? [fn ($p) => $p['type'] === 'subject_only' && $p['infraction_type'] === $item['infraction_type'],
                fn ($p) => $p['type'] === 'subject_cutting' && $p['infraction_type'] === 'cutting_suspected']
            : [fn ($p) => $p['type'] === 'subject_cutting' && $p['infraction_type'] === $item['infraction_type'],
                fn ($p) => $p['type'] === 'subject_only'];
        foreach ($preferences as $test) {
            if ($match = $sameDay->first($test)) {
                return $match;
            }
        }

        return null;
    }

    private function decisionMessage(array $summary, ?string $uniformStatus): string
    {
        if ($uniformStatus !== null) {
            return 'Your request was approved ('.ucfirst($uniformStatus).').';
        }

        $parts = [];
        foreach (['excused' => 'Excused', 'unexcused' => 'Unexcused', 'rejected' => 'returned', 'already' => 'already issued'] as $k => $label) {
            if ($summary[$k] > 0) {
                $parts[] = $summary[$k].' '.$label;
            }
        }

        return 'Your request was reviewed: '.implode(', ', $parts).'.';
    }

    /**
     * The request's incident groups folded into runs of consecutive school days (weekends, holidays and
     * class suspensions do not break a run) of the same infraction type — the unit the Registrar
     * decides on, and can split into single dates.
     *
     * @return array<int,array{key:string,keys:array<int,string>,from:string,to:string,label:string,days:int}>
     */
    public function reviewRuns(AdmissionSlipRequest $request, array $typeLabels): array
    {
        $groups = collect($request->items)
            ->map(fn ($i) => ['key' => $i['infraction_type'].'|'.$i['date'], 'date' => $i['date'], 'type' => $i['infraction_type']])
            ->unique('key')->sortBy([['type', 'asc'], ['date', 'asc']])->values();

        $grade = Section::whereKey($request->section_id)->value('levelid');

        // Days strictly between two adjacent dates of the same type, looked up once.
        $gaps = [];
        foreach ($groups->groupBy('type') as $typed) {
            for ($i = 1; $i < $typed->count(); $i++) {
                $from = CarbonImmutable::parse($typed[$i - 1]['date']);
                $to = CarbonImmutable::parse($typed[$i]['date']);
                for ($d = $from->addDay(); $d->lessThan($to) && $from->diffInDays($d) <= 14; $d = $d->addDay()) {
                    $gaps[] = $d->toDateString();
                }
            }
        }
        $closed = array_flip($this->calendar->nonSchoolDays(array_values(array_unique($gaps)), $grade ? (int) $grade : null));

        $runs = [];
        foreach ($groups->groupBy('type') as $typed) {
            $current = null;
            foreach ($typed as $g) {
                if ($current && $this->onlyClosedBetween($current['to'], $g['date'], $closed)) {
                    $current['keys'][] = $g['key'];
                    $current['to'] = $g['date'];
                } else {
                    if ($current) {
                        $runs[] = $current;
                    }
                    $current = ['keys' => [$g['key']], 'from' => $g['date'], 'to' => $g['date'], 'type' => $g['type']];
                }
            }
            $runs[] = $current;
        }

        $current = $this->currentFor($request);
        $states = fn (array $keys) => collect($keys)->mapWithKeys(fn ($k) => [$k => [
            'resolved' => $current[$k] === null,
            'label' => $current[$k] ? ($typeLabels[$current[$k]['infraction_type']] ?? $current[$k]['infraction_type']) : null,
        ]])->all();

        return collect($runs)->sortBy('from')->values()->map(fn ($r) => [
            'key' => $r['keys'][0],
            'keys' => $r['keys'],
            'from' => $r['from'],
            'to' => $r['to'],
            'label' => $typeLabels[$r['type']] ?? $r['type'],
            'days' => count($r['keys']),
            'states' => $states($r['keys']),
        ])->all();
    }

    /** True when every day strictly between $from and $to is a non-school day (and the gap is at most 14 days). */
    private function onlyClosedBetween(string $from, string $to, array $closed): bool
    {
        $a = CarbonImmutable::parse($from);
        $b = CarbonImmutable::parse($to);
        if ($a->diffInDays($b) > 15) {
            return false;
        }
        for ($d = $a->addDay(); $d->lessThan($b); $d = $d->addDay()) {
            if (! isset($closed[$d->toDateString()])) {
                return false;
            }
        }

        return true;
    }

    public function reject(AdmissionSlipRequest $request, int $reviewerId, string $note): AdmissionSlipRequest
    {
        abort_if(trim($note) === '', 422, 'Remarks are required when returning a request.');

        $locked = DB::transaction(function () use ($request, $reviewerId, $note) {
            $locked = AdmissionSlipRequest::whereKey($request->id)->lockForUpdate()->first();
            abort_unless($locked && $locked->status === 'pending', 422, 'This request has already been reviewed.');

            $locked->update([
                'status' => 'rejected',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'decision_note' => trim($note),
            ]);

            return $locked;
        });

        $this->push->send(
            $locked->student_id,
            'Class Admission Slip request returned',
            trim($note),
            ['type' => 'admission_slip_decision', 'request_id' => $locked->id],
        );

        return $locked->fresh();
    }

    private function defaultOffenseCount(string $infractionType, int $itemsInGroup): ?int
    {
        return match ($infractionType) {
            'absence', 'flag_ceremony_absence', 'flag_retreat_absence' => 1,
            'tardy', 'subject_tardy' => null,
            default => null, // cut_class / cutting_suspected / subject_absence: issue() counts the subjects
        };
    }

    private function notifyRegistrars(AdmissionSlipRequest $request): void
    {
        $student = Student::find($request->student_id);
        $name = $student ? trim("{$student->lastname}, {$student->firstname}") : 'A student';
        $count = count($request->items);

        $registrars = User::where('status', '<>', 'inactive')
            ->whereIn('id', fn ($q) => $q->select('role_user.user_id')->from('role_user')
                ->join('permission_role', 'permission_role.role_id', '=', 'role_user.role_id')
                ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('permissions.name', self::REGISTRAR_PERMISSION))
            ->get();

        foreach ($registrars as $user) {
            NotificationService::notifyUser(
                user: $user,
                requestType: 'Class Admission Slip Request',
                referenceNo: 'Request #'.$request->id,
                newStatus: 'Pending',
                url: route('homeroom-attendance.admission-slips.index', ['section' => $request->section_id]),
                remarks: "{$name} — {$count} item(s)",
            );
        }
    }
}
