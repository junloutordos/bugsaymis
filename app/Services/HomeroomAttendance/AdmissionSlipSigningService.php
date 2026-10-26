<?php

namespace App\Services\HomeroomAttendance;

use App\Models\DigitalSignature;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\Office;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Digital signing of a Class Admission Slip. The people who sign are frozen on the slip at issue time
 * (`signers`): the unit heads of the Registrar, Health Services and Guidance offices (Data Management →
 * Offices), the section's homeroom adviser, and each subject teacher. One person signs once per slip,
 * which covers every role they hold on it. Signatures are ordinary DigitalSignature rows on the slip.
 */
class AdmissionSlipSigningService
{
    public const OFFICE_ROLES = [
        'registrar' => 'Registrar Unit',
        'health' => 'Health Services Unit',
        'guidance' => 'Guidance Unit',
    ];

    public function __construct(private DigitalSignatureService $signatures)
    {
    }

    public function officeHeadId(string $role): ?int
    {
        $id = Office::where('name', self::OFFICE_ROLES[$role])->value('unit_head');

        return $id ? (int) $id : null;
    }

    /**
     * @param  list<array{subject_name:string, teacher_id:int}>  $subjects
     * @return list<array{user_id:int, roles:list<string>, subjects:list<string>}>
     */
    public function resolveSigners(?int $adviserId, array $subjects): array
    {
        $byUser = [];
        $add = function (?int $userId, string $role, ?string $subject = null) use (&$byUser) {
            if (! $userId) {
                return;
            }
            $byUser[$userId] ??= ['user_id' => $userId, 'roles' => [], 'subjects' => []];
            in_array($role, $byUser[$userId]['roles'], true) || $byUser[$userId]['roles'][] = $role;
            $subject !== null && ! in_array($subject, $byUser[$userId]['subjects'], true) && $byUser[$userId]['subjects'][] = $subject;
        };

        foreach (array_keys(self::OFFICE_ROLES) as $role) {
            $add($this->officeHeadId($role), $role);
        }
        $add($adviserId, 'adviser');
        foreach ($subjects as $row) {
            $add((int) $row['teacher_id'], 'teacher', $row['subject_name']);
        }

        return array_values($byUser);
    }

    public function isRegistrarHead(int $userId): bool
    {
        return $this->officeHeadId('registrar') === $userId;
    }

    /**
     * Sign-at-issue guard. Run BEFORE a slip is issued so a wrong PIN, a missing signature image or a non-registrar
     * issuer is refused up front instead of leaving a freshly issued slip unsigned.
     *
     * @throws ValidationException
     */
    public function assertCanSignAtIssue(User $user, ?string $pin): void
    {
        if (! $this->isRegistrarHead($user->id)) {
            throw ValidationException::withMessages([
                'sign_now' => 'Only the Registrar Unit head can sign at issue. Untick "Sign now" — the slip will wait in their For Signatures queue.',
            ]);
        }
        if (empty($user->electronic_signature)) {
            throw ValidationException::withMessages([
                'pin' => 'Set your signature image first (Profile → Signature), then sign again.',
            ]);
        }
        $this->signatures->assertSigningPin($user, $pin);
    }

    /**
     * Signs, as $user, every slip in $slips that names them as a signer (the issuer is the Registrar Unit head).
     *
     * @param  iterable<AdmissionSlip>  $slips
     * @return list<int> ids actually signed
     */
    public function signIssued(User $user, iterable $slips, ?string $pin): array
    {
        $ids = collect($slips)->filter(fn (AdmissionSlip $s) => $this->isSigner($s, $user->id))->pluck('id')->all();

        return $ids === [] ? [] : $this->sign($user, $ids, $pin);
    }

    public function signatureFor(AdmissionSlip $slip, int $userId): ?DigitalSignature
    {
        return DigitalSignature::where('signable_type', AdmissionSlip::class)
            ->where('signable_id', $slip->id)->where('signer_id', $userId)->first();
    }

    /** @return Collection<int, DigitalSignature> keyed by signer id */
    public function signaturesFor(AdmissionSlip $slip): Collection
    {
        return DigitalSignature::where('signable_type', AdmissionSlip::class)
            ->where('signable_id', $slip->id)->get()->keyBy('signer_id');
    }

    public function isSigner(AdmissionSlip $slip, int $userId): bool
    {
        return in_array($userId, $slip->signer_ids ?? [], true);
    }

    /**
     * @param  list<int>  $slipIds
     * @return list<int> ids actually signed
     */
    public function sign(User $user, array $slipIds, ?string $pin): array
    {
        if (empty($user->electronic_signature)) {
            throw ValidationException::withMessages([
                'pin' => 'Set your signature image first (Profile → Signature), then sign again.',
            ]);
        }
        $this->signatures->assertSigningPin($user, $pin);

        $slips = AdmissionSlip::whereIn('id', $slipIds)->with(['student', 'section'])->get();
        abort_if($slips->isEmpty(), 422, 'Nothing to sign.');

        $signed = [];
        DB::transaction(function () use ($slips, $user, &$signed) {
            foreach ($slips as $slip) {
                abort_unless($this->isSigner($slip, $user->id), 403, 'You are not a signer on this slip.');
                if ($this->signatureFor($slip, $user->id)) {
                    continue;   // already signed — idempotent for a batch
                }
                $entry = collect($slip->signers)->firstWhere('user_id', $user->id);
                $this->signatures->sign(
                    signer: $user,
                    signableType: AdmissionSlip::class,
                    signableId: $slip->id,
                    documentTitle: 'Class Admission Slip #'.$slip->id,
                    contentToHash: $this->contentToHash($slip),
                    metadata: ['stage' => 'admission_slip', 'roles' => $entry['roles'] ?? [], 'subjects' => $entry['subjects'] ?? []],
                );
                $signed[] = $slip->id;
            }
        });

        Cache::forget($this->cacheKey($user->id));

        return $signed;
    }

    public function contentToHash(AdmissionSlip $slip): string
    {
        return json_encode([
            'slip' => $slip->id, 'student' => $slip->student_id, 'section' => $slip->section_id,
            'type' => $slip->infraction_type, 'date' => $slip->infraction_date?->toDateString(),
            'start' => $slip->inclusive_start_date?->toDateString(), 'end' => $slip->inclusive_end_date?->toDateString(),
            'count' => $slip->offense_count, 'excused' => $slip->excused_status,
            'subjects' => $slip->subjects_snapshot,
        ]);
    }

    /** Slips naming $userId as a signer: ['pending' => Collection, 'signed' => Collection of [slip, signature]]. */
    public function queueFor(int $userId): array
    {
        $slips = AdmissionSlip::whereNotNull('signer_ids')
            ->whereRaw('JSON_CONTAINS(signer_ids, ?)', [json_encode($userId)])
            ->with(['student', 'section'])->latest('issued_at')->get();

        $mine = DigitalSignature::where('signable_type', AdmissionSlip::class)->where('signer_id', $userId)
            ->whereIn('signable_id', $slips->pluck('id'))->get()->keyBy('signable_id');

        return [
            'pending' => $slips->reject(fn ($s) => $mine->has($s->id))->values(),
            'signed' => $slips->filter(fn ($s) => $mine->has($s->id))->map(fn ($s) => [$s, $mine[$s->id]])->values(),
        ];
    }

    public function isSignerAnywhere(int $userId): bool
    {
        return Cache::remember('badge.slip_signer.u'.$userId, 300, fn () => AdmissionSlip::whereNotNull('signer_ids')
            ->whereRaw('JSON_CONTAINS(signer_ids, ?)', [json_encode($userId)])->exists());
    }

    public function pendingCount(int $userId): int
    {
        return Cache::remember($this->cacheKey($userId), 60, fn () => $this->queueFor($userId)['pending']->count());
    }

    public function forgetCaches(array $userIds): void
    {
        foreach ($userIds as $id) {
            Cache::forget($this->cacheKey((int) $id));
            Cache::forget('badge.slip_signer.u'.$id);
        }
    }

    private function cacheKey(int $userId): string
    {
        return 'badge.slip_sign_pending.u'.$userId;
    }
}
