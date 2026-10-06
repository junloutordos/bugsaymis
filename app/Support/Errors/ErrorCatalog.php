<?php

namespace App\Support\Errors;

final class ErrorCatalog
{
    public static function for(int $status): array
    {
        return match (true) {
            $status === 403 => [
                'code' => 'forbidden', 'title' => 'You don\'t have access to this',
                'message' => 'Your account does not have permission to perform this action.',
                'fixes' => ['Check that you are signed in with the right account.', 'Ask your division chief or HR to grant the access you need.', 'If you believe this is a mistake, report it with the reference ID below.'],
            ],
            $status === 404 => [
                'code' => 'not_found', 'title' => 'We couldn\'t find that',
                'message' => 'The page or record you asked for does not exist or was moved.',
                'fixes' => ['Check the address for typos.', 'Go back and open it from the menu instead.', 'The record may have been deleted or archived.'],
            ],
            $status === 419 => [
                'code' => 'session_expired', 'title' => 'Your session expired',
                'message' => 'For your security you were signed out after a period of inactivity.',
                'fixes' => ['Refresh the page and sign in again.', 'Copy any unsaved text first so you can paste it back.'],
            ],
            $status === 422 => [
                'code' => 'invalid', 'title' => 'Please check the form',
                'message' => 'Some of the information could not be accepted.',
                'fixes' => ['Fix the highlighted fields and try again.', 'Make sure required fields are filled and dates are in order.'],
            ],
            $status === 429 => [
                'code' => 'too_many_requests', 'title' => 'Too many attempts',
                'message' => 'You are sending requests faster than the system allows.',
                'fixes' => ['Wait a moment, then try again.', 'Avoid pressing the button repeatedly.'],
            ],
            $status === 503 => [
                'code' => 'unavailable', 'title' => 'Temporarily unavailable',
                'message' => 'The system is being updated or is under heavy load.',
                'fixes' => ['Wait a minute and refresh the page.', 'If it persists, contact the MIS team with the reference ID.'],
            ],
            $status >= 500 => [
                'code' => 'server_error', 'title' => 'Something went wrong on our side',
                'message' => 'The system hit an unexpected problem. Your data was not changed unless you were told it was saved.',
                'fixes' => ['Try the action again in a moment.', 'Refresh the page and check whether your change was saved.', 'If it keeps happening, press "Report this" so MIS can look into it.'],
            ],
            default => [
                'code' => 'request_failed', 'title' => 'The request could not be completed',
                'message' => 'The system could not complete that action.',
                'fixes' => ['Try again.', 'If it keeps happening, report it with the reference ID below.'],
            ],
        };
    }
}
