<?php

namespace Tests\Feature\Mfa;

use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * The software authenticator is only useful if the REAL library accepts what it produces,
 * so every test here validates against the library's own validators.
 */
class VirtualAuthenticatorTest extends TestCase
{
    private const RP_ID = 'mis.crc.pshs.edu.ph';

    private const ORIGIN = 'https://mis.crc.pshs.edu.ph';

    private SerializerInterface $serializer;

    private AuthenticatorAttestationResponseValidator $attestation;

    private AuthenticatorAssertionResponseValidator $assertion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->serializer = (new WebauthnSerializerFactory(AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])))->create();
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([self::ORIGIN]);
        $this->attestation = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony());
        $this->assertion = AuthenticatorAssertionResponseValidator::create($factory->requestCeremony());
    }

    private function creationOptions(string $userVerification = 'required'): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create('Atlas PSHS-CRC', self::RP_ID),
            PublicKeyCredentialUserEntity::create('ana@crc.pshs.edu.ph', 'user-handle-123', 'Ana Reyes'),
            random_bytes(32),
            [PublicKeyCredentialParameters::createPk(-7)],
            AuthenticatorSelectionCriteria::create(null, $userVerification, 'preferred'),
            'none',
            [],
            60000,
        );
    }

    private function asArray(object $options): array
    {
        return json_decode($this->serializer->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]), true);
    }

    /** The library reads rawId and attestationObject as standard base64; browsers send base64url. PasskeyService must do this too. */
    private function toLibraryShape(array $credential): array
    {
        $std = fn (string $b64url) => strtr($b64url, '-_', '+/').str_repeat('=', (4 - strlen($b64url) % 4) % 4);
        $credential['rawId'] = $std($credential['rawId']);
        if (isset($credential['response']['attestationObject'])) {
            $credential['response']['attestationObject'] = $std($credential['response']['attestationObject']);
        }

        return $credential;
    }

    private function parse(array $credential): PublicKeyCredential
    {
        return $this->serializer->deserialize(json_encode($this->toLibraryShape($credential)), PublicKeyCredential::class, 'json');
    }

    private function register(VirtualAuthenticator $auth, ?PublicKeyCredentialCreationOptions $options = null, ?string $originOverride = null): CredentialRecord
    {
        $options ??= $this->creationOptions();
        $credential = $this->parse($auth->createCredential($this->asArray($options), $originOverride));

        return $this->attestation->check($credential->response, $options, self::RP_ID);
    }

    private function requestOptions(CredentialRecord $record, string $userVerification = 'required'): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            random_bytes(32), self::RP_ID,
            [PublicKeyCredentialDescriptor::create('public-key', $record->publicKeyCredentialId)],
            $userVerification, 60000,
        );
    }

    private function assertWith(VirtualAuthenticator $auth, CredentialRecord $record, ?PublicKeyCredentialRequestOptions $options = null, ?string $originOverride = null, ?int $signCount = null): CredentialRecord
    {
        $options ??= $this->requestOptions($record);
        $credential = $this->parse($auth->getAssertion($this->asArray($options), $originOverride, $signCount));

        return $this->assertion->check($record, $credential->response, $options, self::RP_ID, $record->userHandle);
    }

    public function test_a_registration_from_the_helper_is_accepted_by_the_real_library(): void
    {
        $auth = new VirtualAuthenticator(self::RP_ID, self::ORIGIN);

        $record = $this->register($auth);

        $this->assertSame($auth->credentialId(), rtrim(strtr(base64_encode($record->publicKeyCredentialId), '+/', '-_'), '='));
        $this->assertSame('user-handle-123', $record->userHandle);
        $this->assertSame(0, $record->counter);
        $this->assertTrue($record->uvInitialized);
    }

    public function test_an_assertion_from_the_helper_is_accepted_and_the_counter_moves_on(): void
    {
        $auth = new VirtualAuthenticator(self::RP_ID, self::ORIGIN);
        $record = $this->register($auth);

        // The library updates the record in place, so read each counter right after its own check.
        $afterFirst = $this->assertWith($auth, $record)->counter;
        $afterSecond = $this->assertWith($auth, $record)->counter;

        $this->assertSame(1, $afterFirst);
        $this->assertSame(2, $afterSecond);
    }

    public function test_backup_flags_are_reflected_in_the_record(): void
    {
        $synced = $this->register((new VirtualAuthenticator(self::RP_ID, self::ORIGIN))->withBackupFlags(true, true));
        $bound = $this->register((new VirtualAuthenticator(self::RP_ID, self::ORIGIN))->withBackupFlags(false, false));

        $this->assertTrue($synced->backupEligible);
        $this->assertTrue($synced->backupStatus);
        $this->assertFalse($bound->backupEligible);
        $this->assertFalse($bound->backupStatus);
    }

    public function test_a_tampered_registration_challenge_is_rejected(): void
    {
        $auth = (new VirtualAuthenticator(self::RP_ID, self::ORIGIN))->tamperChallenge();

        $this->expectException(AuthenticatorResponseVerificationException::class);
        $this->register($auth);
    }

    public function test_a_tampered_assertion_challenge_is_rejected(): void
    {
        $auth = new VirtualAuthenticator(self::RP_ID, self::ORIGIN);
        $record = $this->register($auth);

        $this->expectException(AuthenticatorResponseVerificationException::class);
        $this->assertWith($auth->tamperChallenge(), $record);
    }

    public function test_the_wrong_origin_is_rejected_in_both_ceremonies(): void
    {
        $auth = new VirtualAuthenticator(self::RP_ID, self::ORIGIN);
        $record = $this->register($auth);

        try {
            $this->register(new VirtualAuthenticator(self::RP_ID, self::ORIGIN), null, 'https://evil.example');
            $this->fail('registration accepted a wrong origin');
        } catch (AuthenticatorResponseVerificationException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(AuthenticatorResponseVerificationException::class);
        $this->assertWith($auth, $record, null, 'https://evil.example');
    }

    public function test_an_authenticator_for_a_different_relying_party_is_rejected(): void
    {
        $this->expectException(AuthenticatorResponseVerificationException::class);
        $this->register(new VirtualAuthenticator('evil.example', self::ORIGIN));
    }

    public function test_a_missing_user_verification_is_rejected_when_required(): void
    {
        $this->expectException(AuthenticatorResponseVerificationException::class);
        $this->register((new VirtualAuthenticator(self::RP_ID, self::ORIGIN))->withUserVerification(false));
    }

    public function test_a_signature_from_a_different_key_is_rejected(): void
    {
        $auth = new VirtualAuthenticator(self::RP_ID, self::ORIGIN);
        $record = $this->register($auth);
        $impostor = (new VirtualAuthenticator(self::RP_ID, self::ORIGIN))->withCredentialIdOf($auth);

        $this->expectException(AuthenticatorResponseVerificationException::class);
        $this->assertWith($impostor, $record);
    }

    public function test_the_sign_count_can_be_forced_for_counter_tests(): void
    {
        $auth = new VirtualAuthenticator(self::RP_ID, self::ORIGIN);
        $record = $this->register($auth);

        $jumped = $this->assertWith($auth, $record, null, null, 50);

        $this->assertSame(50, $jumped->counter);
    }
}
