<?php

namespace App\Support;

/**
 * The personal token in an activity evaluation link. The form is public, so whoever holds the link answers as that
 * participant: the token is keyed with the app key and cannot be worked out from the participant and activity ids.
 */
final class EvaluationLink
{
    public static function token(int $activityId, string $participantType, int $participantId): string
    {
        return hash_hmac('sha256', "ams-evaluation|{$activityId}|{$participantType}|{$participantId}", (string) config('app.key'));
    }

    public static function url(int $activityId, string $participantType, int $participantId): string
    {
        return route('ams.activities.evaluate.show', [$activityId, self::token($activityId, $participantType, $participantId)]);
    }

    public static function matches(string $token, int $activityId, string $participantType, int $participantId): bool
    {
        return hash_equals(self::token($activityId, $participantType, $participantId), $token);
    }
}
