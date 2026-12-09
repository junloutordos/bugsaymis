<?php

namespace App\Services\Pds;

use App\Models\DigitalSignature;
use App\Models\Pds;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Validation\ValidationException;

/**
 * Employee e-signature on their own PDS. The signature seals a hash of the whole PDS content (PdsSnapshot), so editing
 * the PDS afterwards makes it "changed" — it stops printing and must be signed again.
 */
final class PdsSigningService
{
    public const TITLE = 'Personal Data Sheet — CS Form 212 (Rev. 2026)';

    public function __construct(private readonly DigitalSignatureService $signatures) {}

    public function sign(User $signer, Pds $pds, ?string $pin): DigitalSignature
    {
        // Only the owner signs — an Administrator or HR viewer cannot sign someone else's PDS.
        abort_unless($pds->user_id === $signer->id, 403);

        $this->signatures->assertSigningPin($signer, $pin);
        // Signing a legal statement needs a real credential, not just a logged-in session (a rehearsal by an admin is exempt).
        if ($pin !== DigitalSignatureService::PASSKEY_SENTINEL && empty($signer->signature_pin) && ! app(ImpersonationService::class)->rehearsalApplies()) {
            throw ValidationException::withMessages(['pin' => 'Set your digital signature PIN first (Profile → Digital Signature), then sign your PDS.']);
        }

        return $this->signatures->sign($signer, Pds::class, $pds->id, self::TITLE, PdsSnapshot::hash($pds), [
            'stage' => 'employee_signed',
            'form_version' => '2026',
        ]);
    }

    /** @return array{state:'unsigned'|'valid'|'changed'|'invalid', signature:?DigitalSignature} */
    public function status(Pds $pds): array
    {
        $sig = $pds->signatures()->orderByDesc('signed_at')->orderByDesc('id')->first();
        if (! $sig) {
            return ['state' => 'unsigned', 'signature' => null];
        }
        if ($this->signatures->verify($sig->verification_token) === null) {
            return ['state' => 'invalid', 'signature' => $sig];
        }

        // sign() stores sha256 of the content it is handed, i.e. sha256 of our snapshot hash.
        return ['state' => hash_equals($sig->document_hash, hash('sha256', PdsSnapshot::hash($pds))) ? 'valid' : 'changed', 'signature' => $sig];
    }

    /** What the print/PDF/Excel stamp needs, or null when there is nothing current to vouch for (unsigned / changed). */
    public function signaturePayload(Pds $pds): ?array
    {
        $status = $this->status($pds);
        if ($status['state'] !== 'valid') {
            return null;
        }
        $sig = $status['signature'];
        $owner = User::find($pds->user_id);

        return [
            'token' => $sig->verification_token,
            'signer' => (string) $owner?->name,
            'position' => $owner?->position,
            'signed_at' => DigitalSignatureService::formatSignedAt($sig->signed_at),
            'signed_date' => $sig->signed_at->timezone('Asia/Manila')->format('d/m/Y'),
            'image_data_uri' => $owner ? $this->signatures->getSignatureDataUri($owner) : null,
            'url' => tap(route('document.verify', $sig->verification_token), fn () => \App\Services\Signature\SignedPdfRegistry::tagToken($sig->verification_token)),
            'qr_svg_base64' => '',
        ];
    }
}
