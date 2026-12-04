<?php

namespace App\Mail\Support;

/**
 * Picks the hero illustration (public/images/email/*.png) for an email from its
 * heading, so templates need no change. A template can still force one with
 * @section('illustration', 'reminder').
 */
class EmailArt
{
    /** First match wins: "approval needed" must beat "cancellation". */
    private const RULES = [
        'security' => '/passkey|password|\bpin\b|one-time|verification code|email verification|\botp\b|\bmfa\b|two-step|sign-?in|suspend/i',
        'alert' => '/\bsos\b|emergency|urgent|failed|warning|incident/i',
        'reminder' => '/remind|overdue|expir|deadline|due (soon|today)|pending action|follow.?up/i',
        'approval' => '/approval (needed|required|requested)|needs? your|for (your )?(approval|review|signature|action)|action (needed|required)|signature (needed|request)|sign your|(review|assignment) needed|awaiting|waiting for/i',
        'declined' => '/declin|reject|disapprov|cancel|returned|denied|unavailable/i',
        'approved' => '/approved|completed|accepted|confirmed|verified|released|resolved|reinstated|done\b/i',
        'announcement' => '/announcement|what.?s new|new version|version \d|calendar|schedule|invitation|meeting/i',
    ];

    public static function for(string $heading, ?string $forced = null): string
    {
        if ($forced && is_file(public_path("images/email/{$forced}.png"))) {
            return $forced;
        }

        foreach (self::RULES as $art => $pattern) {
            if (preg_match($pattern, $heading)) {
                return $art;
            }
        }

        return 'document';
    }
}
