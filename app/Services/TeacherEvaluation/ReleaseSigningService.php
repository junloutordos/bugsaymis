<?php

namespace App\Services\TeacherEvaluation;

use App\Models\DigitalSignature;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Auth\Access\AuthorizationException;
use App\Services\PersonNameFormatter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Releasing teacher-evaluation results is signed by the CID Chief with their signature PIN. One DigitalSignature
 * covers the whole release action; each released result points at it (teacher_eval_results.release_signature_id).
 */
class ReleaseSigningService
{
    public const ROLE = 'CID Chief';

    public function __construct(private readonly DigitalSignatureService $signatures) {}

    public function canSign(User $user): bool
    {
        return $user->hasAnyRole([self::ROLE]) || app(ImpersonationService::class)->rehearsalApplies();
    }

    /** Role, then PIN AND signature image (both mandatory; an Administrator's view-as Rehearsal is exempt), then the PIN itself. */
    public function assertCanSign(User $user, ?string $pin): void
    {
        if (! $this->canSign($user)) {
            throw new AuthorizationException('Only the CID Chief can sign and release evaluation results.');
        }
        if (! app(ImpersonationService::class)->rehearsalApplies()) {
            if (empty($user->signature_pin)) {
                throw ValidationException::withMessages(['pin' => 'Set your digital signature PIN first (Profile → Digital Signature). Releases must be signed.']);
            }
            if ($this->signatures->getSignatureDataUri($user) === null) {
                throw ValidationException::withMessages(['pin' => 'Add your signature image first (Profile → Digital Signature). Releases must be signed.']);
            }
        }
        $this->signatures->assertSigningPin($user, $pin);
    }

    /** @return array{can_sign:bool, has_pin:bool, signature_uri:?string} */
    public function readiness(User $user): array
    {
        return [
            'can_sign' => $this->canSign($user),
            'has_pin' => ! empty($user->signature_pin),
            'signature_uri' => $this->signatures->getSignatureDataUri($user),
        ];
    }

    /** @param iterable<\App\Models\TeacherEvaluation\Result> $results the results released in this action */
    public function sign(Period $period, iterable $results, User $signer): DigitalSignature
    {
        // The hash covers the scores as well as the frozen comments/remarks: the QR proves what the sheet shows.
        $rows = collect($results)->map(fn ($r) => [
            $r->id, (int) $r->release_version, $r->released_snapshot,
            $r->gwa, $r->respondent_count, $r->item_scores, $r->section_scores,
        ])->values();

        $sig = $this->signatures->sign(
            $signer, Period::class, $period->id,
            'Teacher Evaluation Results Release — '.$period->name,
            json_encode([$period->id, $rows->all()]),
            ['stage' => 'release', 'result_ids' => $rows->pluck(0)->all()],
        );

        // Freeze what prints later: a replaced signature image or a changed name must never alter an old release.
        $meta = ['signer_name' => app(PersonNameFormatter::class)->formal($signer)];
        $uri = $this->signatures->getSignatureDataUri($signer);
        if ($uri && ($comma = strpos($uri, ',')) !== false) {
            $key = "teacher-evaluations/release-signatures/{$sig->id}.png";
            Storage::disk('s3')->put($key, base64_decode(substr($uri, $comma + 1)), ['ContentType' => 'image/png']);
            $meta['signature_image_key'] = $key;
        }
        $sig->update(['metadata' => array_merge($sig->metadata ?? [], $meta)]);

        return $sig;
    }
}
