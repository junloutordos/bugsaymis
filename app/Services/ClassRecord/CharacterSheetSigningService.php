<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordCharacterSubmission as Submission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Validation\ValidationException;

/**
 * PIN + digital signature on a subject teacher's Character Rating sheet. Signing happens when the
 * teacher marks the sheet complete; reopening (or editing a completed sheet) bumps `signature_cycle`,
 * so the old signature stays as history and only the current round prints as signed.
 */
class CharacterSheetSigningService
{
    public function __construct(private readonly DigitalSignatureService $signatures) {}

    /** PIN and signature image are both mandatory (an Administrator's view-as Rehearsal is exempt). */
    public function assertReadyToSign(User $user, ?string $pin): void
    {
        if (! app(ImpersonationService::class)->rehearsalApplies()) {
            if (empty($user->signature_pin)) {
                throw ValidationException::withMessages(['pin' => 'Set your digital signature PIN first (Profile → Digital Signature). Character ratings must be signed.']);
            }
            if ($this->signatures->getSignatureDataUri($user) === null) {
                throw ValidationException::withMessages(['pin' => 'Add your signature image first (Profile → Digital Signature). Character ratings must be signed.']);
            }
        }
        $this->signatures->assertSigningPin($user, $pin);
    }

    /** For the PIN modal and the "set up your signature" hint. */
    public function readiness(User $user): array
    {
        return ['has_pin' => ! empty($user->signature_pin), 'signature_uri' => $this->signatures->getSignatureDataUri($user)];
    }

    public function sign(ClassRecordQuarter $quarter, Submission $submission, User $signer): DigitalSignature
    {
        $ratings = Rating::where('class_record_quarter_id', $quarter->id)->where('rater_id', $submission->rater_id)
            ->orderBy('class_record_student_id')->get(array_merge(['class_record_student_id'], array_values(Rating::TRAIT_COLUMNS)))->toArray();
        $record = $quarter->classRecord;
        $title = 'Character Rating — '.($record?->subject_name ?? 'Subject').' — '.($record?->year_level_section ?? '').' — Q'.$quarter->quarter;
        $content = json_encode($ratings).'|'.$submission->id.'|'.$submission->signature_cycle.'|'.$submission->rater_id;

        return $this->signatures->sign($signer, Submission::class, $submission->id, $title, $content, [
            'stage' => 'rater', 'cycle' => (int) $submission->signature_cycle, 'quarter' => $quarter->quarter,
            'rater_id' => (int) $submission->rater_id, 'class_record_id' => (int) $quarter->class_record_id,
        ]);
    }

    /** The signature of the sheet's current round, if it is complete and signed. */
    public function current(?Submission $submission): ?DigitalSignature
    {
        if (! $submission || ! $submission->isComplete()) {
            return null;
        }

        return DigitalSignature::with('signer')
            ->where('signable_type', Submission::class)->where('signable_id', $submission->id)
            ->orderByDesc('signed_at')->get()
            ->first(fn ($s) => (int) ($s->metadata['cycle'] ?? 1) === (int) $submission->signature_cycle);
    }
}
