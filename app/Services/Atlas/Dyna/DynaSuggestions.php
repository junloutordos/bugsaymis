<?php

namespace App\Services\Atlas\Dyna;

use App\Models\User;

/** Starter questions that fit what this person can actually ask. */
class DynaSuggestions
{
    public function for(User $user): array
    {
        $general = [
            'How do I file a leave application?',
            'Where do I find my payslip?',
            'What can I do on this page?',
        ];

        if ($user->hasAnyRole(['Administrator', 'OCD', 'DivisionChief', 'CID Chief'])) {
            return [
                'Who is on leave this week?',
                'Which items need my attention?',
                'How is teacher attendance this month compared with last month?',
                ...$general,
            ];
        }

        return $general;
    }
}
