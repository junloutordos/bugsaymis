<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmailSuppression;
use App\Services\Mail\SnsMessageVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SNS endpoint for SES bounce/complaint events (configuration-set event
 * destination). Permanent bounces and complaints are added to
 * email_suppressions; everything else is ignored.
 */
class SesWebhookController extends Controller
{
    public function __invoke(Request $request, SnsMessageVerifier $verifier)
    {
        // SNS posts JSON with Content-Type text/plain, so read the raw body.
        $message = json_decode($request->getContent(), true);

        if (! is_array($message) || ! $verifier->isValid($message)) {
            return response()->json(['message' => 'Invalid SNS message.'], 403);
        }

        $topic = config('services.ses.sns_topic_arn');
        if (! $topic || ($message['TopicArn'] ?? null) !== $topic) {
            return response()->json(['message' => 'Unexpected topic.'], 403);
        }

        if ($message['Type'] === 'SubscriptionConfirmation') {
            Http::timeout(5)->get($message['SubscribeURL']);

            return response()->json(['message' => 'Subscription confirmed.']);
        }

        if ($message['Type'] === 'Notification') {
            $this->handleEvent(json_decode($message['Message'] ?? '', true) ?: []);
        }

        return response()->json(['message' => 'OK']);
    }

    private function handleEvent(array $event): void
    {
        $type = $event['eventType'] ?? $event['notificationType'] ?? null;

        if ($type === 'Bounce' && ($event['bounce']['bounceType'] ?? null) === 'Permanent') {
            foreach ($event['bounce']['bouncedRecipients'] ?? [] as $r) {
                $this->suppress($r['emailAddress'] ?? null, 'bounce', $r['diagnosticCode'] ?? null);
            }
        } elseif ($type === 'Complaint') {
            foreach ($event['complaint']['complainedRecipients'] ?? [] as $r) {
                $this->suppress($r['emailAddress'] ?? null, 'complaint', $event['complaint']['complaintFeedbackType'] ?? null);
            }
        }
    }

    private function suppress(?string $email, string $reason, ?string $detail): void
    {
        if (! $email) {
            return;
        }
        EmailSuppression::suppress($email, $reason, $detail ? mb_substr($detail, 0, 250) : null);
        Log::warning('SES suppression added', ['email_hash' => substr(hash('sha256', mb_strtolower($email)), 0, 12), 'reason' => $reason]);
    }
}
