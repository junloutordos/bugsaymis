<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Verifies the signature on an Amazon SNS HTTP(S) message so the SES webhook
 * only acts on messages AWS really sent. Done by hand because the official
 * validator package isn't installed and fetches the signing cert with
 * file_get_contents (allow_url_fopen is Off in prod).
 */
class SnsMessageVerifier
{
    private const SIGNED_KEYS = [
        'Notification' => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
        'SubscriptionConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
        'UnsubscribeConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
    ];

    public function isValid(array $message): bool
    {
        $type = $message['Type'] ?? null;
        if (! isset(self::SIGNED_KEYS[$type], $message['Signature'], $message['SigningCertURL'])) {
            return false;
        }

        $algo = match ($message['SignatureVersion'] ?? null) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => null,
        };
        if ($algo === null || ! $this->isTrustedCertUrl($message['SigningCertURL'])) {
            return false;
        }

        $cert = Cache::remember(
            'sns-cert:'.md5($message['SigningCertURL']),
            now()->addDay(),
            fn () => Http::timeout(5)->get($message['SigningCertURL'])->body(),
        );
        $key = openssl_pkey_get_public($cert);
        $signature = base64_decode($message['Signature'], true);
        if ($key === false || $signature === false) {
            return false;
        }

        return openssl_verify($this->stringToSign($message, $type), $signature, $key, $algo) === 1;
    }

    /**
     * Only the SNS regional host of the configured topic may serve the signing
     * cert, and only at its fixed SimpleNotificationService-<hex>.pem path.
     */
    public function isTrustedCertUrl(string $url): bool
    {
        $region = explode(':', (string) config('services.ses.sns_topic_arn'))[3] ?? '';
        if (preg_match('/^[a-z0-9-]+$/', $region) !== 1) {
            return false;
        }

        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') === "sns.{$region}.amazonaws.com"
            && array_intersect_key($parts, array_flip(['port', 'user', 'pass', 'query', 'fragment'])) === []
            && preg_match('#^/SimpleNotificationService-[0-9a-f]+\.pem$#', $parts['path'] ?? '') === 1;
    }

    private function stringToSign(array $message, string $type): string
    {
        $out = '';
        foreach (self::SIGNED_KEYS[$type] as $key) {
            if (isset($message[$key])) {
                $out .= $key."\n".$message[$key]."\n";
            }
        }

        return $out;
    }
}
