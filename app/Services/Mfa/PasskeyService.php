<?php

namespace App\Services\Mfa;

use App\Models\MfaPasskey;
use App\Models\User;
use App\Services\AuditLogger;
use Cose\Algorithm\Manager as AlgorithmManager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\EdDSA\Ed25519;
use Cose\Algorithm\Signature\RSA\RS256;
use Illuminate\Database\UniqueConstraintViolationException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys (WebAuthn) as an additional second factor. TOTP stays the baseline, so a passkey can only be
 * registered by someone who already has TOTP set up.
 */
class PasskeyService
{
    public const SESSION_KEY = 'mfa_webauthn_challenge';

    private ?SerializerInterface $serializer = null;

    public function enabled(): bool
    {
        return (bool) config('mfa.passkeys.enabled');
    }

    public function has(User $user): bool
    {
        return $user->passkeys()->exists();
    }

    // ─── Registration ────────────────────────────────────────────────────────

    /** @return array<string,mixed> creation options, JSON-ready for navigator.credentials.create() */
    public function registrationOptions(User $user): array
    {
        $this->requireTotp($user);

        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create((string) config('mfa.issuer'), $this->rpId()),
            PublicKeyCredentialUserEntity::create($user->email, $this->userHandle($user), $user->name ?: $user->email),
            random_bytes(32),
            [
                PublicKeyCredentialParameters::createPk(-7),   // ES256
                PublicKeyCredentialParameters::createPk(-257), // RS256
                PublicKeyCredentialParameters::createPk(-8),   // EdDSA
            ],
            AuthenticatorSelectionCriteria::create(null, AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED, AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $user->passkeys()->get()->map(fn (MfaPasskey $p) => PublicKeyCredentialDescriptor::create('public-key', self::fromB64Url($p->credential_id), $p->transports ?? []))->all(),
            (int) config('mfa.passkeys.timeout_ms'),
        );

        $json = $this->serializer()->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
        $this->storeChallenge('registration', $user, $json);

        return json_decode($json, true);
    }

    /**
     * Verify the browser's attestation and save the passkey.
     *
     * @param  array<string,mixed>  $credential  PublicKeyCredential.toJSON() from the browser
     */
    public function register(User $user, array $credential, string $name): MfaPasskey
    {
        $this->requireTotp($user);

        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new PasskeyException('Give the passkey a name of up to 100 characters.', 'name');
        }

        // Consumed first, so a failed attempt can never be retried with the same challenge.
        $options = $this->serializer()->deserialize($this->pullChallenge('registration', $user), PublicKeyCredentialCreationOptions::class, 'json');

        try {
            $parsed = $this->serializer()->deserialize(json_encode($this->toLibraryShape($credential)), PublicKeyCredential::class, 'json');
            if (! $parsed->response instanceof AuthenticatorAttestationResponse) {
                throw new \InvalidArgumentException('Not an attestation response.');
            }
            $record = $this->attestationValidator()->check($parsed->response, $options, $this->rpId());
        } catch (\Throwable $e) {
            \Log::notice('Passkey registration rejected: '.$e->getMessage(), ['user_id' => $user->getKey()]);
            throw new PasskeyException('That passkey could not be verified. Please try again.', 'invalid');
        }

        $credentialId = self::toB64Url($record->publicKeyCredentialId);
        if (MfaPasskey::where('credential_id', $credentialId)->exists()) {
            throw new PasskeyException('That passkey is already registered.', 'duplicate');
        }

        try {
            $passkey = MfaPasskey::create([
                'user_id' => $user->getKey(),
                'credential_id' => $credentialId,
                'source' => $this->serializer()->serialize($record, 'json'),
                'sign_count' => $record->counter,
                'name' => $name,
                'aaguid' => (string) $record->aaguid,
                'transports' => $record->transports,
                'backup_eligible' => (bool) $record->backupEligible,
                'backed_up' => (bool) $record->backupStatus,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new PasskeyException('That passkey is already registered.', 'duplicate');
        }

        $this->audit('mfa.passkey_added', $user, ['name' => $name, 'device_type' => $this->deviceType($passkey)]);

        return $passkey;
    }

    public function rename(User $user, int $id, string $name): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new PasskeyException('Give the passkey a name of up to 100 characters.', 'name');
        }

        $passkey = $this->owned($user, $id);
        $passkey->update(['name' => $name]);
        $this->audit('mfa.passkey_renamed', $user, ['name' => $name]);
    }

    public function remove(User $user, int $id): void
    {
        $passkey = $this->owned($user, $id);
        $name = $passkey->name;
        $passkey->delete();
        $this->audit('mfa.passkey_removed', $user, ['name' => $name]);
    }

    /** 'synced' (copied between a person's devices), 'device' (stays on this device) or 'security_key' (USB/NFC/Bluetooth key). */
    public function deviceType(MfaPasskey $passkey): string
    {
        $transports = $passkey->transports ?? [];

        if (array_intersect($transports, ['usb', 'nfc', 'ble']) && ! array_intersect($transports, ['internal', 'hybrid'])) {
            return 'security_key';
        }

        return $passkey->backed_up ? 'synced' : 'device';
    }

    // ─── Internals (shared with the sign-in half) ────────────────────────────

    protected function owned(User $user, int $id): MfaPasskey
    {
        return $user->passkeys()->whereKey($id)->first()
            ?? throw new PasskeyException('That passkey was not found.', 'not_found');
    }

    protected function requireTotp(User $user): void
    {
        if (! $user->hasMfaEnabled()) {
            throw new PasskeyException('Set up your authenticator app first, then you can add a passkey.', 'totp_required');
        }
    }

    protected function rpId(): string
    {
        return (string) config('mfa.passkeys.rp_id');
    }

    /** Opaque, stable per-user handle: no email, no database id. */
    protected function userHandle(User $user): string
    {
        return hash_hmac('sha256', 'webauthn-user:'.$user->getKey(), (string) config('app.key'), true);
    }

    protected function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(
            AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])
        ))->create();
    }

    protected function ceremonyFactory(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins((array) config('mfa.passkeys.origins'));

        $algorithms = [ES256::create(), RS256::create()];
        if (class_exists(Ed25519::class) && function_exists('sodium_crypto_sign_verify_detached')) {
            $algorithms[] = Ed25519::create();
        }
        $factory->setAlgorithmManager(AlgorithmManager::create()->add(...$algorithms));

        return $factory;
    }

    protected function attestationValidator(): AuthenticatorAttestationResponseValidator
    {
        return AuthenticatorAttestationResponseValidator::create($this->ceremonyFactory()->creationCeremony());
    }

    /** The library reads rawId and attestationObject as standard base64; browsers send base64url. */
    protected function toLibraryShape(array $credential): array
    {
        $std = fn ($v) => is_string($v) ? strtr($v, '-_', '+/').str_repeat('=', (4 - strlen($v) % 4) % 4) : $v;

        $credential['rawId'] = $std($credential['rawId'] ?? null);
        if (isset($credential['response']['attestationObject'])) {
            $credential['response']['attestationObject'] = $std($credential['response']['attestationObject']);
        }

        return $credential;
    }

    protected function storeChallenge(string $type, User $user, string $optionsJson): void
    {
        session()->put(self::SESSION_KEY, [
            'type' => $type,
            'user_id' => $user->getKey(),
            'options' => $optionsJson,
            'expires_at' => now()->addSeconds((int) config('mfa.passkeys.challenge_ttl_seconds'))->getTimestamp(),
        ]);
    }

    /** Single use: removed from the session whether or not it turns out to be valid. */
    protected function pullChallenge(string $type, User $user): string
    {
        $stored = session()->pull(self::SESSION_KEY);

        if (! is_array($stored)
            || ($stored['type'] ?? null) !== $type
            || ($stored['user_id'] ?? null) !== $user->getKey()
            || ($stored['expires_at'] ?? 0) < now()->getTimestamp()) {
            throw new PasskeyException('That passkey request expired. Please start again.', 'expired');
        }

        return $stored['options'];
    }

    protected static function toB64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    protected static function fromB64Url(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/').str_repeat('=', (4 - strlen($text) % 4) % 4), true);
    }

    protected function audit(string $action, User $user, array $new = []): void
    {
        try {
            AuditLogger::log([
                'action' => $action,
                'auditable_type' => User::class,
                'auditable_id' => $user->getKey(),
                'new_values' => $new ?: null,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Passkey audit failed: '.$e->getMessage());
        }
    }
}
