<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;

/**
 * A software WebAuthn authenticator for tests: a real P-256 key, real authenticator data and real ECDSA signatures,
 * returned in the JSON shape a browser's PublicKeyCredential.toJSON() produces (base64url everywhere).
 * It exists so tests can exercise registration and sign-in without a physical device.
 */
class VirtualAuthenticator
{
    private const FLAG_UP = 0x01;

    private const FLAG_UV = 0x04;

    private const FLAG_BE = 0x08;

    private const FLAG_BS = 0x10;

    private const FLAG_AT = 0x40;

    private \OpenSSLAsymmetricKey $key;

    private string $credentialId;

    private ?string $userHandle = null;

    private int $signCount = 0;

    private bool $userVerified = true;

    private bool $backupEligible = false;

    private bool $backedUp = false;

    private bool $tamper = false;

    public function __construct(private string $rpId, private string $origin)
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new \RuntimeException('OpenSSL could not create a P-256 key: '.openssl_error_string());
        }
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /** The next response carries a different challenge than the one asked for. */
    public function tamperChallenge(): self
    {
        $this->tamper = true;

        return $this;
    }

    public function withUserVerification(bool $verified): self
    {
        $this->userVerified = $verified;

        return $this;
    }

    /** Backup eligible / backed up flags: (true,true) = a synced passkey, (false,false) = device-bound. */
    public function withBackupFlags(bool $eligible, bool $backedUp): self
    {
        $this->backupEligible = $eligible;
        $this->backedUp = $backedUp;

        return $this;
    }

    /** Pretend to be another authenticator's credential (same id, different private key). */
    public function withCredentialIdOf(self $other): self
    {
        $this->credentialId = $other->credentialId;

        return $this;
    }

    public function credentialId(): string
    {
        return self::b64url($this->credentialId);
    }

    /** @param array<string,mixed> $options creation options as serialized by the library */
    public function createCredential(array $options, ?string $originOverride = null): array
    {
        $challenge = self::unb64url($options['challenge']);
        $this->userHandle = self::unb64url($options['user']['id']);

        $flags = self::FLAG_UP | self::FLAG_AT
            | ($this->userVerified ? self::FLAG_UV : 0)
            | ($this->backupEligible ? self::FLAG_BE : 0)
            | ($this->backedUp ? self::FLAG_BS : 0);

        $authData = hash('sha256', $this->rpId, true)
            .chr($flags)
            .pack('N', 0)
            .str_repeat("\0", 16) // AAGUID: none
            .pack('n', strlen($this->credentialId)).$this->credentialId
            .$this->coseKey();

        $attestationObject = (string) MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));

        return [
            'id' => $this->credentialId(),
            'rawId' => $this->credentialId(),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => (object) [],
            'response' => [
                'clientDataJSON' => self::b64url($this->clientData('webauthn.create', $challenge, $originOverride)),
                'attestationObject' => self::b64url($attestationObject),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $options request options as serialized by the library
     * @param int|null $signCount force the counter (for rollback tests); null = count up by one
     */
    public function getAssertion(array $options, ?string $originOverride = null, ?int $signCount = null): array
    {
        $challenge = self::unb64url($options['challenge']);
        $this->signCount = $signCount ?? $this->signCount + 1;

        $flags = self::FLAG_UP
            | ($this->userVerified ? self::FLAG_UV : 0)
            | ($this->backupEligible ? self::FLAG_BE : 0)
            | ($this->backedUp ? self::FLAG_BS : 0);

        $authData = hash('sha256', $this->rpId, true).chr($flags).pack('N', $this->signCount);
        $clientData = $this->clientData('webauthn.get', $challenge, $originOverride);

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        $response = [
            'authenticatorData' => self::b64url($authData),
            'clientDataJSON' => self::b64url($clientData),
            'signature' => self::b64url($signature),
        ];
        if ($this->userHandle !== null) {
            $response['userHandle'] = self::b64url($this->userHandle);
        }

        return [
            'id' => $this->credentialId(),
            'rawId' => $this->credentialId(),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => (object) [],
            'response' => $response,
        ];
    }

    private function clientData(string $type, string $challenge, ?string $originOverride): string
    {
        if ($this->tamper) {
            $challenge = $challenge ^ str_repeat("\xFF", strlen($challenge));
        }

        return json_encode([
            'type' => $type,
            'challenge' => self::b64url($challenge),
            'origin' => $originOverride ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);
    }

    /** COSE_Key for an ES256 (P-256) public key. */
    private function coseKey(): string
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];

        return (string) MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))      // kty: EC2
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))     // alg: ES256
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))     // crv: P-256
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)));
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64url(string $text): string
    {
        return base64_decode(strtr($text, '-_', '+/').str_repeat('=', (4 - strlen($text) % 4) % 4), true) ?: '';
    }
}
