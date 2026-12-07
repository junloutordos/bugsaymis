<?php

namespace App\Services\HR;

use App\Models\HR\LeaveApplication;
use App\Models\HR\StudyLeavePeriod;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Tags employees on Full-time / Partial study leave and keeps the DTR and the legacy
 * users.on_study_leave flag (read by Faculty Loading and the hazard report) in step.
 */
class StudyLeaveService
{
    private const DOC_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** The period of the given type covering a date, or null. */
    public function periodFor(int $userId, string $date, ?string $type = null): ?StudyLeavePeriod
    {
        return StudyLeavePeriod::where('user_id', $userId)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->covering($date)
            ->orderByDesc('date_from')
            ->first();
    }

    /** All dated periods for a user touching a range (preloaded by DTR generation). */
    public function periodsOverlapping(int $userId, string $from, string $to): Collection
    {
        return StudyLeavePeriod::where('user_id', $userId)
            ->whereNotNull('date_from')->whereNotNull('date_to')
            ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)
            ->get();
    }

    /**
     * @param  array  $data  type, basis(system|manual), date_from/date_to (manual), leave_application_id (system),
     *                       reference, approving_authority, approved_on, remarks, document_base64, document_name
     */
    public function save(User $user, array $data, ?StudyLeavePeriod $period, int $actorId): StudyLeavePeriod
    {
        $basis = $data['basis'];
        $type  = $data['type'];

        if ($basis === 'system') {
            $application = LeaveApplication::with('leaveType')
                ->where('id', $data['leave_application_id'] ?? 0)
                ->where('user_id', $user->id)
                ->where('status', 'approved')
                ->first();
            if (! $application || strtoupper((string) $application->leaveType?->code) !== 'STUDY') {
                throw ValidationException::withMessages([
                    'leave_application_id' => 'Pick an approved Study Leave application of this employee.',
                ]);
            }
            $from = Carbon::parse($application->date_from)->toDateString();
            $to   = Carbon::parse($application->date_to)->toDateString();
        } else {
            $from = $data['date_from'];
            $to   = $data['date_to'];
            foreach (['reference' => 'the approval reference', 'approving_authority' => 'the approving authority', 'approved_on' => 'the approval date'] as $k => $label) {
                if (blank($data[$k] ?? null)) {
                    throw ValidationException::withMessages([$k => "Enter {$label} of the manual approval."]);
                }
            }
        }

        $overlap = StudyLeavePeriod::where('user_id', $user->id)
            ->when($period, fn ($q) => $q->whereKeyNot($period->id))
            ->whereNotNull('date_from')
            ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['date_from' => 'These dates overlap another study-leave period of this employee.']);
        }

        return DB::transaction(function () use ($user, $data, $period, $actorId, $basis, $type, $from, $to) {
            $period ??= new StudyLeavePeriod(['user_id' => $user->id, 'created_by' => $actorId]);
            $oldFrom = $period->date_from?->toDateString();
            $oldTo   = $period->date_to?->toDateString();

            $period->fill([
                'type'                 => $type,
                'basis'                => $basis,
                'date_from'            => $from,
                'date_to'              => $to,
                'leave_application_id' => $basis === 'system' ? $data['leave_application_id'] : null,
                'reference'            => $basis === 'manual' ? $data['reference'] : null,
                'approving_authority'  => $basis === 'manual' ? $data['approving_authority'] : null,
                'approved_on'          => $basis === 'manual' ? $data['approved_on'] : null,
                'remarks'              => $data['remarks'] ?? null,
                'updated_by'           => $actorId,
            ]);

            if (! empty($data['document_base64'])) {
                $this->storeDocument($period, $user->id, $data['document_base64'], $data['document_name'] ?? null);
            }

            $period->save();

            $this->syncUserFlag($user->id);
            $this->replot($user->id, array_filter([$oldFrom, $oldTo, $from, $to]));

            return $period;
        });
    }

    public function remove(StudyLeavePeriod $period): void
    {
        $userId = $period->user_id;
        $dates  = array_filter([$period->date_from?->toDateString(), $period->date_to?->toDateString()]);

        DB::transaction(function () use ($period, $userId) {
            if ($period->document_path) {
                Storage::disk('s3')->delete($period->document_path);
            }
            $period->delete();
            $this->syncUserFlag($userId);
        });

        $this->replot($userId, $dates);
    }

    /**
     * users.on_study_leave stays true only for Full-time study leave in force today (or still awaiting
     * details), so Faculty Loading and the hazard report keep excluding exactly those people.
     */
    public function syncUserFlag(int $userId): void
    {
        $today = now()->toDateString();

        $onLeave = StudyLeavePeriod::where('user_id', $userId)
            ->where('type', StudyLeavePeriod::TYPE_FULL)
            ->where(fn ($q) => $q->whereNull('date_from')
                ->orWhere(fn ($w) => $w->whereDate('date_from', '<=', $today)->whereDate('date_to', '>=', $today)))
            ->exists();

        User::whereKey($userId)->update(['on_study_leave' => $onLeave]);
    }

    public function syncAllFlags(): int
    {
        $ids = User::where('on_study_leave', true)->pluck('id')
            ->merge(StudyLeavePeriod::pluck('user_id'))->unique();
        foreach ($ids as $id) {
            $this->syncUserFlag($id);
        }

        return $ids->count();
    }

    /** Regenerate the DTR over the span of the old and new dates (up to today) so the tag shows or clears. */
    private function replot(int $userId, array $dates): void
    {
        if (! $dates) {
            return;
        }
        sort($dates);
        $from = $dates[0];
        $to   = min(end($dates), now()->toDateString());
        if ($from > $to) {
            return;
        }
        app(DTRService::class)->generate($userId, $from, $to);
    }

    private function storeDocument(StudyLeavePeriod $period, int $userId, string $dataUri, ?string $name): void
    {
        if (! preg_match('#^data:[\w/+.-]+;base64,(.+)$#s', $dataUri, $m)) {
            throw ValidationException::withMessages(['document_base64' => 'The scan must be a PDF, JPG or PNG.']);
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || strlen($bytes) > 8 * 1024 * 1024) {
            throw ValidationException::withMessages(['document_base64' => 'The scan is unreadable or larger than 8 MB.']);
        }
        // Trust the bytes, not the declared type: a page renamed .pdf must not get through.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::DOC_MIMES[$mime])) {
            throw ValidationException::withMessages(['document_base64' => 'The scan must be a PDF, JPG or PNG.']);
        }

        if ($period->document_path) {
            Storage::disk('s3')->delete($period->document_path);
        }
        $key = 'study-leave/'.$userId.'/'.now()->format('YmdHis').'-'.bin2hex(random_bytes(4)).'.'.self::DOC_MIMES[$mime];
        Storage::disk('s3')->put($key, $bytes, ['ContentType' => $mime]);

        $period->document_path = $key;
        $period->document_name = $name ? mb_substr(basename($name), 0, 255) : basename($key);
    }
}
